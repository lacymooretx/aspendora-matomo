<?php

namespace Piwik\Plugins\AspendoraIdentity;

use Piwik\Common;
use Piwik\DataTable;
use Piwik\Db;
use Piwik\Period\Factory as PeriodFactory;
use Piwik\Piwik;

/**
 * API for the known-visitor identity graph. Lists identities that were
 * active (last_seen) within the requested period, best leads first.
 */
class API extends \Piwik\Plugin\API
{
    public function getKnownVisitors($idSite, $period, $date)
    {
        Piwik::checkUserHasViewAccess($idSite);
        [$start, $end] = $this->periodToRange($period, $date);
        $table = Common::prefixTable(AspendoraIdentity::TABLE);
        $link = Common::prefixTable(CrmLinks::LINK_TABLE);
        // CRM email-link identities (user id crm:<code>) take name/company/status/owner from the CRM lookup
        $rows = Db::fetchAll(
            "SELECT i.user_id, i.email, i.ghl_contact_id, i.first_name, i.last_name, i.company,
                    i.nb_visits, i.nb_actions, i.lead_score, i.is_hot_intent, i.last_seen,
                    l.name AS crm_name, l.company AS crm_company, l.title AS crm_title, l.status AS crm_status,
                    l.owner AS crm_owner, l.crm_url
             FROM `$table` i
             LEFT JOIN `$link` l ON l.found = 1 AND i.user_id = CONCAT('crm:', l.code)
             WHERE i.idsite = ? AND i.last_seen BETWEEN ? AND ?
             ORDER BY i.lead_score DESC, i.last_seen DESC
             LIMIT 1000",
            [(int) $idSite, $start . ' 00:00:00', $end . ' 23:59:59']
        );
        $dt = new DataTable();
        foreach ($rows as $r) {
            $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
            if ($r['crm_name']) {
                $name = $r['crm_name'];
            }
            $label = $name !== '' ? $name : ($r['email'] ?: $r['user_id']);
            $dt->addRowFromSimpleArray([
                'label'       => $label,
                'email'       => $r['email'] ?: '',
                'company'     => $r['crm_company'] ?: ($r['company'] ?: ''),
                'title'       => $r['crm_title'] ?: '',
                'crm_status'  => $r['crm_status'] ?: '',
                'crm_owner'   => $r['crm_owner'] ?: '',
                'source'      => $r['crm_name'] !== null ? 'CRM email' : (strpos($r['user_id'], 'crm:') === 0 ? 'CRM email (unmatched)' : 'Website'),
                'nb_visits'   => (int) $r['nb_visits'],
                'nb_actions'  => (int) $r['nb_actions'],
                'lead_score'  => (int) $r['lead_score'],
                'hot_intent'  => $r['is_hot_intent'] ? '🔥' : '',
                'last_seen'   => $r['last_seen'],
                'ghl_contact' => $r['ghl_contact_id'] ?: '',
                'crm_url'     => $r['crm_url'] ?: '',
            ]);
        }
        return $dt;
    }

    private function periodToRange($period, $date): array
    {
        $periodObj = PeriodFactory::build($period, $date);
        return [
            $periodObj->getDateStart()->toString('Y-m-d'),
            $periodObj->getDateEnd()->toString('Y-m-d'),
        ];
    }
}
