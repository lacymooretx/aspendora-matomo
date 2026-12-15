<?php

namespace Piwik\Plugins\AspendoraIdentity;

/**
 * Pure rules for CRM email-link codes. No database, no I/O, so it is unit-tested directly.
 *
 * A CRM sequence email puts utm_source=crm and utm_term=<code> on every aspendora.com link. The code
 * is the lead's or contact's random `aspLinkToken` ("c" + 10 of [a-z0-9]); Matomo stores utm_term as
 * the visit's campaign keyword (log_visit.referer_keyword). bundle.js also sets the user id
 * `crm:<code>`, but only after consent and a human signal.
 *
 * Mail security gateways open every link in an email, and they run JavaScript, so a raw "visit with
 * a code" is usually a scanner. Production on 2026-12-14: one code had 70 visits from 61 networks
 * in four hours, almost all AWS/GCP, 0 seconds and 1 action. classify() decides whether a coded
 * visit was a person. Only person visits get the CRM name and company.
 */
class CrmLinkCode
{
    public const PATTERN = '/^c[a-z0-9]{10}$/';
    public const USER_ID_PREFIX = 'crm:';

    public const PERSON = 'person';
    public const SCANNER = 'scanner';
    public const PENDING = 'pending';

    /** Seconds on site that count as a person without any other signal. */
    public const MIN_SECONDS = 10;
    /** More than BURST_MAX visits on one code within BURST_SECONDS = a scanner burst. */
    public const BURST_MAX = 3;
    public const BURST_SECONDS = 600;
    /** A visit that has not qualified yet stays undecided while its last action is this recent. */
    public const PENDING_SECONDS = 1800;

    /**
     * Networks that are data centres, not offices or homes. Matched against the resolved org
     * name and the reverse-DNS host of the visit's network prefix.
     */
    private const CLOUD_KEYWORDS = [
        'amazonaws', 'amazon technologies', 'amazon.com', 'aws', 'googleusercontent', 'google cloud',
        'google llc', '1e100.net', 'azure', 'microsoft corporation', 'cloudapp.net', 'msedge.net',
        'digitalocean', 'linode', 'akamai', 'vultr', 'ovh', 'hetzner', 'oracle cloud', 'oraclecloud',
        'fastly', 'cloudflare', 'leaseweb', 'choopa', 'contabo', 'scaleway', 'alibaba', 'tencent',
        'proofpoint', 'mimecast', 'barracuda', 'forcepoint', 'zscaler', 'paloalto', 'fortinet',
        'trendmicro', 'ironport', 'messagelabs',
        'hosting', 'datacenter', 'data center', 'colocation', 'colo', 'vps',
    ];

    /** Normalise and validate a code; null when it is not a CRM link code. */
    public static function normalise(?string $raw): ?string
    {
        $code = strtolower(trim((string) $raw));
        return preg_match(self::PATTERN, $code) ? $code : null;
    }

    /** The code inside a `crm:<code>` user id, or null. */
    public static function fromUserId(?string $userId): ?string
    {
        $userId = (string) $userId;
        if (strpos($userId, self::USER_ID_PREFIX) !== 0) {
            return null;
        }
        return self::normalise(substr($userId, strlen(self::USER_ID_PREFIX)));
    }

    /**
     * The code a visit carries: the identified user id wins, otherwise the campaign keyword.
     *
     * @return array{0: ?string, 1: ?string} [code, source] with source 'uid' or 'campaign'
     */
    public static function codeOfVisit(?string $userId, ?string $refererKeyword, $refererType): array
    {
        $code = self::fromUserId($userId);
        if ($code !== null) {
            return [$code, 'uid'];
        }
        // referer_type 6 = Common::REFERRER_TYPE_CAMPAIGN
        if ((int) $refererType === 6) {
            $code = self::normalise($refererKeyword);
            if ($code !== null) {
                return [$code, 'campaign'];
            }
        }
        return [null, null];
    }

    public static function isCloudNetwork(?string $label): bool
    {
        $label = strtolower((string) $label);
        if (trim($label) === '') {
            return false;
        }
        // whole-word match for the short ones ("aws", "colo", "vps") so "lawson.com" stays a company
        foreach (self::CLOUD_KEYWORDS as $kw) {
            if (strlen($kw) <= 4) {
                if (preg_match('/(^|[^a-z])' . preg_quote($kw, '/') . '([^a-z]|$)/', $label)) {
                    return true;
                }
            } elseif (strpos($label, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Person, scanner, or not decided yet?
     *
     * Kept compatible with the CRM's MatomoClickService::classify() (aspendora-crm-main 2e2cdfd5f3), plus
     * one extra rule (data-centre networks), so Matomo is never looser than the CRM:
     * 1. More than BURST_MAX visits on one code within BURST_SECONDS is a scanner burst: all of them.
     * 2. A data-centre network is a scanner, whatever else it did (some scanners wait 15 s).
     * 3. A `crm:` user id means bundle.js saw a real interaction or a second page: person.
     * 4. MIN_SECONDS on site, or two page views: person.
     * 5. Not qualified yet and the last action is under PENDING_SECONDS ago: pending (rechecked next run).
     * 6. Otherwise scanner. A real person who bounces at once is lost; that is the accepted cost of not
     *    putting a lead's name on bot traffic.
     *
     * @return array{0: string, 1: string} [quality, reason]
     */
    public static function classify(
        string $source,
        int $totalSeconds,
        int $pageViews,
        ?string $networkLabel,
        bool $inBurst = false,
        int $secondsSinceLastAction = PHP_INT_MAX
    ): array {
        if ($inBurst) {
            return [self::SCANNER, 'burst'];
        }
        if (self::isCloudNetwork($networkLabel)) {
            return [self::SCANNER, 'cloud network'];
        }
        if ($source === 'uid') {
            return [self::PERSON, 'interacted'];
        }
        if ($totalSeconds >= self::MIN_SECONDS) {
            return [self::PERSON, 'time on site'];
        }
        if ($pageViews >= 2) {
            return [self::PERSON, 'pages'];
        }
        if ($secondsSinceLastAction < self::PENDING_SECONDS) {
            return [self::PENDING, 'too early'];
        }
        return [self::SCANNER, 'no engagement'];
    }

    /**
     * Which visits are in a scanner burst: more than BURST_MAX visits of one code whose start times
     * fall within any BURST_SECONDS window. Input: [idvisit => unix start time] for ONE code.
     *
     * @param array<int, int> $starts
     * @return array<int, bool> idvisit => true for every visit inside a burst
     */
    public static function burstVisits(array $starts): array
    {
        asort($starts);
        $ids = array_keys($starts);
        $times = array_values($starts);
        $out = [];
        $n = count($times);
        $j = 0;
        for ($i = 0; $i < $n; $i++) {
            while ($times[$i] - $times[$j] > self::BURST_SECONDS) {
                $j++;
            }
            if ($i - $j + 1 > self::BURST_MAX) {
                for ($k = $j; $k <= $i; $k++) {
                    $out[$ids[$k]] = true;
                }
            }
        }
        return $out;
    }

    /**
     * Keep only the fields Matomo may hold from a lookup result. Email and phone are never stored
     * (Lacy, 2026-12-14); the lookup does not send them, and this whitelist makes sure of it.
     *
     * @param array<string, mixed> $r
     * @return array<string, string|int|null>
     */
    public static function sanitiseLookup(array $r): array
    {
        $s = function ($k, $max) use ($r) {
            $v = $r[$k] ?? null;
            if ($v === null || is_array($v) || is_object($v)) {
                return null;
            }
            $v = trim((string) $v);
            return $v === '' ? null : mb_substr($v, 0, $max);
        };
        $type = $s('type', 20);
        $url = $s('crmUrl', 255);
        if ($url !== null && !preg_match('#^https://[a-z0-9.-]+/#i', $url)) {
            $url = null;
        }
        return [
            'crm_type'        => in_array($type, ['Lead', 'Contact'], true) ? $type : null,
            'crm_id'          => $s('id', 40),
            'name'            => $s('name', 150),
            'company'         => $s('company', 190),
            'title'           => $s('title', 150),
            'industry'        => $s('industry', 100),
            'city'            => $s('city', 100),
            'state'           => $s('state', 100),
            'status'          => $s('status', 60),
            'is_client'       => !empty($r['isClient']) ? 1 : 0,
            'lifecycle_stage' => $s('lifecycleStage', 60),
            'score'           => isset($r['score']) && is_numeric($r['score']) ? (int) $r['score'] : null,
            'score_band'      => $s('scoreBand', 30),
            'owner'           => $s('owner', 100),
            'brand'           => $s('brand', 60),
            'sequence'        => $s('sequence', 150),
            'crm_url'         => $url,
        ];
    }
}
