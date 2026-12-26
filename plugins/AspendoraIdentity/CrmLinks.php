<?php

namespace Piwik\Plugins\AspendoraIdentity;

use Piwik\Access;
use Piwik\Archive\ArchiveInvalidator;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Db;
use Piwik\Log\LoggerInterface;
use Piwik\Plugin\Manager;
use Piwik\Plugins\AspendoraCompanies\NetworkOwner;
use Piwik\Plugins\AspendoraCompanies\Resolver;
use Piwik\Plugins\CustomDimensions\API as CustomDimensionsApi;
use Piwik\Site;

/**
 * CRM email-link clicks → who clicked (see CrmLinkCode for the rules).
 *
 * Every run (host cron every 10 min, hourly task as fallback):
 *  1. find visits carrying a CRM link code (user id `crm:<code>` or campaign keyword) in the window;
 *  2. classify each as person / scanner / pending and record it in aspendora_crm_visit;
 *  3. look up codes that have a person visit and are new or more than a day old (≤50 per call);
 *  4. write four visit custom dimensions (CRM company, industry, lead status, owner) on person
 *     visits, clear them where a visit turned out not to be a person;
 *  5. invalidate the report days that changed, so the next archive run picks the values up.
 * Matomo never stores the lead's email address or phone number from this.
 */
class CrmLinks
{
    public const LINK_TABLE = 'aspendora_crm_link';
    public const VISIT_TABLE = 'aspendora_crm_visit';

    /** Custom dimension name => aspendora_crm_link column. Names are how existing dimensions are found. */
    public const DIMENSIONS = [
        'CRM company'     => 'company',
        'CRM industry'    => 'industry',
        'CRM lead status' => 'status',
        'CRM owner'       => 'owner',
    ];

    /** Visit dimension that marks automated visits, so "People only" can hide them in the Visits Log. */
    public const VISIT_TYPE_DIMENSION = 'Visit type';
    public const VISIT_TYPE_SCANNER = 'Mail scanner';
    public const VISIT_TYPE_BOT = 'Data-centre bot';

    private const RELOOKUP_HOURS = 24;
    private const RELOOKUP_SEEN_DAYS = 30;
    private const RDNS_CAP = 50;
    private const VISIT_RETENTION_DAYS = 400;

    private CrmLookupClient $client;
    private LoggerInterface $logger;
    private bool $dryRun;
    /** @var array<string, ?string> */
    private array $rdnsCache = [];
    private int $rdnsCalls = 0;

    public function __construct(CrmLookupClient $client, LoggerInterface $logger, bool $dryRun = false)
    {
        $this->client = $client;
        $this->logger = $logger;
        $this->dryRun = $dryRun;
    }

    /**
     * @return array{visits: array<int, array<string, mixed>>, looked_up: int, dims_changed: int, days_invalidated: int}
     */
    public function run(int $days = 3): array
    {
        $days = max(1, min(400, $days));
        if (!$this->dryRun) {
            $this->resolveNetworks();
        }
        $visits = $this->classifyVisits($days);
        $summary = ['visits' => $visits, 'looked_up' => 0, 'dims_changed' => 0, 'days_invalidated' => 0];
        if ($this->dryRun) {
            return $summary;
        }
        $this->saveVisits($visits);
        $summary['looked_up'] = $this->lookupCodes();
        $this->pruneLinks();
        [$changed, $daysInvalidated] = $this->writeDimensions($days);
        $summary['dims_changed'] = $changed;
        $summary['days_invalidated'] = $daysInvalidated;
        Db::query(
            'DELETE FROM `' . Common::prefixTable(self::VISIT_TABLE) . '` WHERE visit_start < ?',
            [gmdate('Y-m-d H:i:s', time() - self::VISIT_RETENTION_DAYS * 86400)]
        );
        $this->logger->info('AspendoraIdentity CRM links: {v} coded visits, {p} person, {l} looked up, {d} dimension rows changed', [
            'v' => count($visits),
            'p' => count(array_filter($visits, fn($v) => $v['quality'] === CrmLinkCode::PERSON)),
            'l' => $summary['looked_up'],
            'd' => $changed,
        ]);
        return $summary;
    }

    /** Name newly seen networks first, so today's data-centre visits are labelled in this run, not tomorrow's. */
    private function resolveNetworks(): void
    {
        if (!Manager::getInstance()->isPluginActivated('AspendoraCompanies')) {
            return;
        }
        try {
            (new Resolver($this->logger))->run();
        } catch (\Exception $e) {
            $this->logger->error('AspendoraIdentity CRM links: network lookup failed: {m}', ['m' => $e->getMessage()]);
        }
    }

    /** @return array<int, array<string, mixed>> idvisit => classified visit */
    private function classifyVisits(int $days): array
    {
        $logVisit = Common::prefixTable('log_visit');
        $orgs = Common::prefixTable('aspendora_ip_org');
        $crmVisit = Common::prefixTable(self::VISIT_TABLE);
        $hasOrgs = $this->tableExists($orgs);
        $hasPrefix = $this->columnExists($logVisit, 'aspendora_org_prefix');
        $now = time();
        $windowStart = $now - $days * 86400;

        $orgSelect = $hasOrgs && $hasPrefix ? 'o.org, o.rdns, o.resolved_at' : 'NULL AS org, NULL AS rdns, NULL AS resolved_at';
        $orgJoin = $hasOrgs && $hasPrefix ? "LEFT JOIN `$orgs` o ON o.prefix = v.aspendora_org_prefix" : '';
        $prefix = $hasPrefix ? 'v.aspendora_org_prefix' : 'NULL';
        $rows = Db::fetchAll(
            "SELECT v.idvisit, v.idsite, v.user_id, v.referer_keyword, v.referer_type,
                    v.visit_first_action_time, v.visit_last_action_time, v.visit_total_time,
                    $prefix AS net_prefix, $orgSelect, cv.network AS known_network
             FROM `$logVisit` v
             $orgJoin
             LEFT JOIN `$crmVisit` cv ON cv.idvisit = v.idvisit
             WHERE v.visit_last_action_time > ?
               AND (v.user_id LIKE 'crm:%'
                    OR (v.referer_type = 6 AND v.referer_keyword REGEXP '^[cC][a-zA-Z0-9]{10}$'))",
            [gmdate('Y-m-d H:i:s', $windowStart - CrmLinkCode::CONTEXT_SECONDS)]
        );
        if (!$rows) {
            return [];
        }
        $coded = [];
        foreach ($rows as $r) {
            [$code] = CrmLinkCode::codeOfVisit($r['user_id'], $r['referer_keyword'], $r['referer_type']);
            if ($code !== null) {
                $coded[(int) $r['idvisit']] = [
                    'code'    => $code,
                    'start'   => Date::factory($r['visit_first_action_time'])->getTimestamp(),
                    'last'    => Date::factory($r['visit_last_action_time'])->getTimestamp(),
                    'seconds' => (int) $r['visit_total_time'],
                ];
            }
        }
        $verdicts = CrmLinkCode::classifyWindow($coded, $windowStart, $now);
        // visits before the window were only needed as burst neighbours
        $rows = array_filter($rows, fn($r) => isset($verdicts[(int) $r['idvisit']]));
        $pageViews = $this->pageViews(array_column($rows, 'idvisit'));

        $visits = [];
        foreach ($rows as $r) {
            [$code, $source] = CrmLinkCode::codeOfVisit($r['user_id'], $r['referer_keyword'], $r['referer_type']);
            $id = (int) $r['idvisit'];
            $visits[$id] = [
                'idvisit'     => $id,
                'idsite'      => (int) $r['idsite'],
                'code'        => $code,
                'source'      => $source,
                'visit_start' => $r['visit_first_action_time'],
                'seconds'     => (int) $r['visit_total_time'],
                'pages'       => $pageViews[$id] ?? 0,
                'since_last'  => $now - $coded[$id]['last'],
                'network'     => $this->networkLabel($r),
                'quality'     => $verdicts[$id][0],
                'reason'      => $verdicts[$id][1],
            ];
        }
        return $visits;
    }

    /** "org rdns" for the visit's network; resolves an unresolved IPv4 prefix by rDNS once. */
    private function networkLabel(array $r): ?string
    {
        if ($r['known_network'] !== null && $r['known_network'] !== '') {
            return $r['known_network'];
        }
        $label = trim(($r['org'] ?? '') . ' ' . ($r['rdns'] ?? ''));
        if ($label !== '') {
            return mb_substr($label, 0, 190);
        }
        $prefix = (string) ($r['net_prefix'] ?? '');
        if ($prefix === '' || strpos($prefix, ':') !== false || !empty($r['resolved_at'])) {
            return null;
        }
        if (!array_key_exists($prefix, $this->rdnsCache)) {
            if ($this->rdnsCalls >= self::RDNS_CAP) {
                return null;
            }
            $this->rdnsCalls++;
            $ip = $prefix . '.1';
            $host = filter_var($ip, FILTER_VALIDATE_IP) ? @gethostbyaddr($ip) : false;
            $this->rdnsCache[$prefix] = ($host && $host !== $ip) ? mb_substr($host, 0, 190) : null;
        }
        return $this->rdnsCache[$prefix];
    }

    /** @return array<int, int> idvisit => page views */
    private function pageViews(array $idVisits): array
    {
        $out = [];
        $link = Common::prefixTable('log_link_visit_action');
        $action = Common::prefixTable('log_action');
        foreach (array_chunk(array_map('intval', $idVisits), 500) as $chunk) {
            $rows = Db::fetchAll(
                "SELECT a.idvisit, COUNT(*) n FROM `$link` a
                 JOIN `$action` u ON u.idaction = a.idaction_url
                 WHERE a.idvisit IN (" . implode(',', $chunk) . ") AND u.type = 1
                 GROUP BY a.idvisit"
            );
            foreach ($rows as $r) {
                $out[(int) $r['idvisit']] = (int) $r['n'];
            }
        }
        return $out;
    }

    private function saveVisits(array $visits): void
    {
        $table = Common::prefixTable(self::VISIT_TABLE);
        $now = gmdate('Y-m-d H:i:s');
        foreach ($visits as $v) {
            Db::query(
                "INSERT INTO `$table` (idvisit, idsite, code, source, quality, reason, network, visit_start, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE code = VALUES(code), source = VALUES(source), quality = VALUES(quality),
                    reason = VALUES(reason), network = VALUES(network), updated_at = VALUES(updated_at)",
                [$v['idvisit'], $v['idsite'], $v['code'], $v['source'], $v['quality'], $v['reason'],
                 $v['network'], $v['visit_start'], $now]
            );
        }
    }

    /** Look up codes that have a person visit and are new or stale. Returns codes looked up. */
    private function lookupCodes(): int
    {
        if (!$this->client->isConfigured()) {
            $this->logger->warning('AspendoraIdentity CRM links: ASPENDORA_ESPO_URL / ASPENDORA_ESPO_BRIDGE_KEY not set; no lookup');
            return 0;
        }
        $visit = Common::prefixTable(self::VISIT_TABLE);
        $link = Common::prefixTable(self::LINK_TABLE);
        $codes = array_column(Db::fetchAll(
            "SELECT DISTINCT cv.code FROM `$visit` cv
             LEFT JOIN `$link` l ON l.code = cv.code
             WHERE cv.quality = ?
               AND cv.visit_start > ?
               AND (l.code IS NULL OR l.looked_up_at < ?)
             LIMIT 500",
            [
                CrmLinkCode::PERSON,
                gmdate('Y-m-d H:i:s', time() - self::RELOOKUP_SEEN_DAYS * 86400),
                gmdate('Y-m-d H:i:s', time() - self::RELOOKUP_HOURS * 3600),
            ]
        ), 'code');
        $done = 0;
        foreach (array_chunk($codes, CrmLookupClient::MAX_CODES) as $chunk) {
            try {
                $results = $this->client->lookup($chunk);
            } catch (\Exception $e) {
                $this->logger->error('AspendoraIdentity CRM links: lookup failed: {m}', ['m' => $e->getMessage()]);
                break;
            }
            foreach ($results as $code => $raw) {
                $this->saveLink($code, $raw);
                $done++;
            }
        }
        return $done;
    }

    private function saveLink(string $code, ?array $raw): void
    {
        $link = Common::prefixTable(self::LINK_TABLE);
        $f = $raw === null ? array_fill_keys(array_keys(CrmLinkCode::sanitiseLookup([])), null) : CrmLinkCode::sanitiseLookup($raw);
        $f['is_client'] = (int) ($f['is_client'] ?? 0);
        $cols = array_keys($f);
        $sql = "INSERT INTO `$link` (code, found, looked_up_at, " . implode(', ', $cols) . ")
                VALUES (?, ?, ?, " . implode(', ', array_fill(0, count($cols), '?')) . ")
                ON DUPLICATE KEY UPDATE found = VALUES(found), looked_up_at = VALUES(looked_up_at), "
            . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $cols));
        Db::query($sql, array_merge([$code, $raw === null ? 0 : 1, gmdate('Y-m-d H:i:s')], array_values($f)));
    }

    /**
     * CRM details are kept only for codes that have a person visit. A code whose visits all turned out to be
     * scanners loses its stored name and company.
     */
    private function pruneLinks(): void
    {
        $link = Common::prefixTable(self::LINK_TABLE);
        $visit = Common::prefixTable(self::VISIT_TABLE);
        Db::query(
            "DELETE l FROM `$link` l
             LEFT JOIN `$visit` cv ON cv.code = l.code AND cv.quality = ?
             WHERE cv.code IS NULL",
            [CrmLinkCode::PERSON]
        );
    }

    /** Sites whose automated visits get the Visit type label (env ASPENDORA_VISIT_TYPE_SITES, default "1,2"). */
    public static function visitTypeSites(): array
    {
        $raw = getenv('ASPENDORA_VISIT_TYPE_SITES');
        $raw = $raw === false || trim($raw) === '' ? '1,2' : $raw;
        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    /**
     * Desired dimension values per visit in the window, then one UPDATE per visit that differs.
     *  - coded CRM visits: CRM company/industry/status/owner on person visits whose code the CRM knows;
     *    Visit type "Mail scanner" on scanner visits;
     *  - other visits on visitTypeSites(): Visit type "Data-centre bot" (data-centre network, under 10 s);
     *  - any visit in the window still carrying a Visit type it no longer deserves is cleared.
     *
     * @return array{0: int, 1: int} [visit rows changed, report days invalidated]
     */
    private function writeDimensions(int $days): array
    {
        $visit = Common::prefixTable(self::VISIT_TABLE);
        $link = Common::prefixTable(self::LINK_TABLE);
        $logVisit = Common::prefixTable('log_visit');
        $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        // Coded visits are picked by start time, the stale check below by last action. The extra day keeps a visit
        // that straddles the window edge in $want, so its label is not cleared as stale.
        $codedSince = gmdate('Y-m-d H:i:s', time() - $days * 86400 - CrmLinkCode::CONTEXT_SECONDS);

        /** @var array<int, array{idsite: int, start: string, f: array<string, ?string>}> $want */
        $want = [];
        $codedSites = [];
        $rows = Db::fetchAll(
            "SELECT cv.idvisit, cv.idsite, cv.quality, cv.visit_start,
                    l.found, l.company, l.industry, l.status, l.owner
             FROM `$visit` cv LEFT JOIN `$link` l ON l.code = cv.code
             WHERE cv.visit_start > ?",
            [$codedSince]
        );
        foreach ($rows as $r) {
            $isPerson = $r['quality'] === CrmLinkCode::PERSON && (int) $r['found'] === 1;
            $f = [];
            foreach (self::DIMENSIONS as $field) {
                $f[$field] = $isPerson && $r[$field] !== null ? mb_substr($r[$field], 0, 255) : null;
            }
            $f['visit_type'] = $r['quality'] === CrmLinkCode::SCANNER ? self::VISIT_TYPE_SCANNER : null;
            $want[(int) $r['idvisit']] = ['idsite' => (int) $r['idsite'], 'start' => $r['visit_start'], 'f' => $f];
            $codedSites[(int) $r['idsite']] = true;
        }

        $typeSites = self::visitTypeSites();
        $orgs = Common::prefixTable('aspendora_ip_org');
        if ($typeSites && $this->tableExists($orgs) && $this->columnExists($logVisit, 'aspendora_org_prefix')) {
            $in = implode(',', array_map('intval', $typeSites));
            $owner = $this->columnExists($orgs, 'asn_org') ? 'o.asn_org' : 'NULL AS asn_org';
            $bots = Db::fetchAll(
                "SELECT v.idvisit, v.idsite, v.visit_first_action_time, v.visit_total_time, o.org, o.rdns, $owner
                 FROM `$logVisit` v
                 JOIN `$orgs` o ON o.prefix = v.aspendora_org_prefix
                 WHERE v.idsite IN ($in) AND v.visit_last_action_time > ? AND v.visit_total_time < ?",
                [$since, CrmLinkCode::MIN_SECONDS]
            );
            foreach ($bots as $r) {
                $id = (int) $r['idvisit'];
                if (isset($want[$id])) {
                    continue; // coded visits are decided above
                }
                // the query already limits these visits to under MIN_SECONDS
                if (
                    CrmLinkCode::isDataCentreBot(trim(($r['org'] ?? '') . ' ' . ($r['rdns'] ?? '')), (int) $r['visit_total_time'])
                    || NetworkOwner::isDataCentre($r['asn_org'])
                ) {
                    $want[$id] = ['idsite' => (int) $r['idsite'], 'start' => $r['visit_first_action_time'],
                                  'f' => ['visit_type' => self::VISIT_TYPE_BOT]];
                }
            }
        }

        $columnsBySite = [];
        foreach (array_unique(array_merge(array_keys($codedSites), $typeSites)) as $idSite) {
            $names = isset($codedSites[$idSite])
                ? array_merge(self::DIMENSIONS, [self::VISIT_TYPE_DIMENSION => 'visit_type'])
                : [self::VISIT_TYPE_DIMENSION => 'visit_type'];
            $columnsBySite[$idSite] = $this->ensureDimensions((int) $idSite, $names);
            // clear stale labels: visits in the window that carry a Visit type but are no longer wanted
            $typeCol = $columnsBySite[$idSite]['visit_type'] ?? null;
            if ($typeCol) {
                $stale = Db::fetchAll(
                    "SELECT idvisit, visit_first_action_time FROM `$logVisit`
                     WHERE idsite = ? AND visit_last_action_time > ? AND `$typeCol` IS NOT NULL",
                    [(int) $idSite, $since]
                );
                foreach ($stale as $r) {
                    $id = (int) $r['idvisit'];
                    if (!isset($want[$id])) {
                        $want[$id] = ['idsite' => (int) $idSite, 'start' => $r['visit_first_action_time'],
                                      'f' => ['visit_type' => null]];
                    }
                }
            }
        }

        $changed = 0;
        $dates = [];
        foreach ($want as $id => $w) {
            $cols = $columnsBySite[$w['idsite']] ?? [];
            $set = [];
            foreach ($w['f'] as $field => $value) {
                if (isset($cols[$field])) {
                    $set[$cols[$field]] = $value;
                }
            }
            if (!$set) {
                continue;
            }
            $have = Db::fetchRow(
                'SELECT ' . implode(', ', array_map(fn($c) => "`$c`", array_keys($set))) . " FROM `$logVisit` WHERE idvisit = ?",
                [$id]
            );
            if (!$have || $have == $set) {
                continue;
            }
            Db::query(
                "UPDATE `$logVisit` SET " . implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($set))) . ' WHERE idvisit = ?',
                array_merge(array_values($set), [$id])
            );
            $changed++;
            $day = Date::factory($w['start'], Site::getTimezoneFor($w['idsite']))->toString('Y-m-d'); // UTC -> site-local day
            $dates[$w['idsite']][$day] = true;
        }
        Db::query(
            "UPDATE `$visit` cv JOIN `$link` l ON l.code = cv.code SET cv.dims_written = (cv.quality = ? AND l.found = 1)
             WHERE cv.visit_start > ?",
            [CrmLinkCode::PERSON, $codedSince]
        );
        Db::query("UPDATE `$visit` SET dims_written = 0 WHERE visit_start > ? AND quality <> ?", [$codedSince, CrmLinkCode::PERSON]);

        $invalidated = 0;
        if ($dates) {
            $invalidator = StaticContainer::get(ArchiveInvalidator::class);
            foreach ($dates as $idSite => $daySet) {
                $dateObjects = array_map(fn($d) => Date::factory($d), array_keys($daySet));
                $invalidator->markArchivesAsInvalidated([$idSite], $dateObjects, 'day');
                $invalidated += count($dateObjects);
            }
        }
        return [$changed, $invalidated];
    }

    /**
     * Make sure the named visit dimensions exist and are active on the site.
     *
     * @param array<string, string> $names dimension name => field key
     * @return array<string, string> field key => log_visit column (custom_dimension_N); missing if no free slot
     */
    public function ensureDimensions(int $idSite, array $names): array
    {
        return Access::doAsSuperUser(function () use ($idSite, $names) {
            $api = CustomDimensionsApi::getInstance();
            $byName = [];
            foreach ($api->getConfiguredCustomDimensions($idSite) as $d) {
                if ($d['scope'] === 'visit') {
                    $byName[$d['name']] = $d;
                }
            }
            $out = [];
            foreach ($names as $name => $field) {
                if (!isset($byName[$name])) {
                    try {
                        $api->configureNewCustomDimension(
                            $idSite,
                            $name,
                            'visit',
                            1,
                            [],
                            true,
                            $field === 'visit_type'
                                ? 'Set by AspendoraIdentity on automated visits (mail scanners on CRM links, data-centre bots under 10 s). Empty = a person.'
                                : 'Set by AspendoraIdentity from the CRM when a person clicks a CRM email link.'
                        );
                    } catch (\Exception $e) {
                        $this->logger->error('AspendoraIdentity CRM links: cannot create dimension "{n}" on site {s}: {m}', [
                            'n' => $name, 's' => $idSite, 'm' => $e->getMessage(),
                        ]);
                        continue;
                    }
                    foreach ($api->getConfiguredCustomDimensions($idSite) as $d) {
                        if ($d['scope'] === 'visit' && $d['name'] === $name) {
                            $byName[$name] = $d;
                        }
                    }
                }
                if (isset($byName[$name]) && $byName[$name]['active']) {
                    $out[$field] = 'custom_dimension_' . (int) $byName[$name]['index'];
                }
            }
            return $out;
        });
    }

    private function tableExists(string $table): bool
    {
        return (bool) Db::fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );
    }

    private function columnExists(string $table, string $column): bool
    {
        return (bool) Db::fetchOne(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );
    }
}
