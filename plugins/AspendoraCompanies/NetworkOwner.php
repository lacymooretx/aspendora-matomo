<?php

namespace Piwik\Plugins\AspendoraCompanies;

/**
 * Who a network is registered to, for networks whose reverse DNS says nothing. Uses Team Cymru's free
 * IP-to-ASN service over DNS, so only the /24 (IPv4) or /48 (IPv6) prefix leaves the server, never a full IP.
 *
 * The owner is used to spot data-centre bots only. It is not shown as a company: an ISP's name on a visit says
 * nothing about who the visitor works for.
 */
class NetworkOwner
{
    /**
     * Owners that rent servers or run crawlers, matched against the ASN name. Left out on purpose, because people
     * browse through them: Cloudflare, Akamai and Fastly (Apple Private Relay), Zscaler and Cisco Umbrella (office
     * proxies), M247 and Datacamp (VPN exits), and every access provider.
     */
    private const DATA_CENTRE_OWNERS = [
        'amazon.com', 'microsoft corporation', 'google llc', 'meta platforms', 'tencent', 'alibaba',
        'constant company', 'digitalocean', 'linode', 'ovh sas', 'ovh us', 'hetzner', 'leaseweb', 'contabo', 'scaleway',
        'oracle-bmc', 'hostroyale', 'colocrossing', 'hostpapa', 'egihosting', 'limestone networks', 'logicweb',
        'ip volume', 'zenlayer', 'cyberzone', 'hosting', 'datacenter', 'data center', '-idc',
    ];

    public static function isDataCentre(?string $owner): bool
    {
        $owner = strtolower((string) $owner);
        foreach (self::DATA_CENTRE_OWNERS as $name) {
            if (strpos($owner, $name) !== false) {
                return true;
            }
        }
        return false;
    }

    /** DNS name that answers "which ASN announces this prefix", or null for a malformed prefix. */
    public static function originQuery(string $prefix): ?string
    {
        if (strpos($prefix, ':') === false) {
            return filter_var($prefix . '.0', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                ? implode('.', array_reverse(explode('.', $prefix))) . '.origin.asn.cymru.com'
                : null;
        }
        $packed = @inet_pton(rtrim($prefix, ':') . '::');
        if ($packed === false) {
            return null;
        }
        $nibbles = str_split(substr(bin2hex($packed), 0, 12)); // the /48
        return implode('.', array_reverse($nibbles)) . '.origin6.asn.cymru.com';
    }

    /** First ASN in an origin answer such as "20473 | 95.179.208.0/20 | FR | ripencc | 2018-08-01". */
    public static function parseOrigin(string $txt): ?int
    {
        return preg_match('/^\s*(\d+)/', $txt, $m) ? (int) $m[1] : null;
    }

    /** Name in an ASN answer such as "20473 | US | arin | 2001-06-15 | AS-VULTR - The Constant Company, LLC, US". */
    public static function parseName(string $txt): ?string
    {
        $name = trim(explode('|', $txt, 5)[4] ?? '');
        return $name !== '' ? mb_substr($name, 0, 190) : null;
    }

    /**
     * @param array<int, string> $names ASN => name, filled as it goes so each ASN is asked for once per run
     * @return ?string owner name; '' when the prefix has no known owner; null when DNS did not answer (try again later)
     */
    public static function lookup(string $prefix, array &$names): ?string
    {
        $query = self::originQuery($prefix);
        if ($query === null) {
            return '';
        }
        $answer = @dns_get_record($query, DNS_TXT);
        if ($answer === false) {
            return null;
        }
        $asn = self::parseOrigin($answer[0]['txt'] ?? '');
        if ($asn === null) {
            return '';
        }
        if (!isset($names[$asn])) {
            $answer = @dns_get_record("AS$asn.asn.cymru.com", DNS_TXT);
            if ($answer === false) {
                return null;
            }
            $names[$asn] = self::parseName($answer[0]['txt'] ?? '') ?? "AS$asn";
        }
        return $names[$asn];
    }
}
