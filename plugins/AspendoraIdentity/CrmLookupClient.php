<?php

namespace Piwik\Plugins\AspendoraIdentity;

use Exception;

/**
 * Client for the CRM's link-code lookup:
 *   GET <ASPENDORA_ESPO_URL>/?entryPoint=AspLinkCodeLookup&codes=c1,c2   (max 50)
 *   header X-Asp-Key: <ASPENDORA_ESPO_BRIDGE_KEY>   (a header, never the URL, so it stays out of logs)
 * Response {"results": {"<code>": {...} | null}}. It never returns an email address or phone number.
 *
 * ASPENDORA_CRM_LOOKUP_URL, when set, replaces the base URL (staging points it at a stub).
 */
class CrmLookupClient
{
    public const MAX_CODES = 50;

    public function isConfigured(): bool
    {
        return (bool) ($this->baseUrl() && getenv('ASPENDORA_ESPO_BRIDGE_KEY'));
    }

    /**
     * @param string[] $codes valid codes only
     * @return array<string, array<string, mixed>|null> code => raw result (null = unknown code)
     */
    public function lookup(array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map([CrmLinkCode::class, 'normalise'], $codes))));
        if (!$codes) {
            return [];
        }
        if (count($codes) > self::MAX_CODES) {
            throw new Exception('CRM lookup takes at most ' . self::MAX_CODES . ' codes per call');
        }
        $url = rtrim($this->baseUrl(), '/') . '/?entryPoint=AspLinkCodeLookup&codes=' . implode(',', $codes);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => ['X-Asp-Key: ' . getenv('ASPENDORA_ESPO_BRIDGE_KEY'), 'Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false) {
            throw new Exception('CRM link-code lookup failed: ' . $err);
        }
        if ($code !== 200) {
            throw new Exception('CRM link-code lookup HTTP ' . $code);
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['results']) || !is_array($data['results'])) {
            throw new Exception('CRM link-code lookup: unexpected response');
        }
        $out = [];
        foreach ($codes as $c) {
            $r = $data['results'][$c] ?? null;
            $out[$c] = is_array($r) ? $r : null;
        }
        return $out;
    }

    private function baseUrl(): string
    {
        return (string) (getenv('ASPENDORA_CRM_LOOKUP_URL') ?: getenv('ASPENDORA_ESPO_URL'));
    }
}
