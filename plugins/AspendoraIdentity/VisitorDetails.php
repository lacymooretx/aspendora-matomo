<?php

namespace Piwik\Plugins\AspendoraIdentity;

use Piwik\Common;
use Piwik\Db;
use Piwik\Plugins\Live\VisitorDetailsAbstract;
use Piwik\View;

/**
 * Visitor log, visitor profile and Live API: who clicked a CRM email link.
 *
 * Adds to each visit that carries a CRM link code:
 *   crmLinkQuality  person | scanner | pending (also returned by Live.getLastVisitsDetails, so the CRM can
 *                   read Matomo's verdict instead of keeping its own copy of the rule)
 *   crmLink         name, company, title, industry, city, state, status, owner, sequence, crmUrl, ...
 *                   (person visits whose code the CRM knows only)
 * Costs one primary-key query per coded visit, none for any other visit.
 */
class VisitorDetails extends VisitorDetailsAbstract
{
    public function extendVisitorDetails(&$visitor)
    {
        [$code] = CrmLinkCode::codeOfVisit(
            $this->details['user_id'] ?? null,
            $this->details['referer_keyword'] ?? null,
            $this->details['referer_type'] ?? null
        );
        if ($code === null || empty($this->details['idvisit'])) {
            return;
        }
        $row = Db::fetchRow(
            'SELECT cv.quality, cv.reason, l.found, l.crm_type, l.name, l.company, l.title, l.industry, l.city,
                    l.state, l.status, l.is_client, l.lifecycle_stage, l.score, l.score_band, l.owner, l.brand,
                    l.sequence, l.crm_url
             FROM `' . Common::prefixTable(CrmLinks::VISIT_TABLE) . '` cv
             LEFT JOIN `' . Common::prefixTable(CrmLinks::LINK_TABLE) . '` l ON l.code = cv.code
             WHERE cv.idvisit = ?',
            [(int) $this->details['idvisit']]
        );
        if (!$row) {
            $visitor['crmLinkQuality'] = CrmLinkCode::PENDING;
            return;
        }
        $visitor['crmLinkQuality'] = $row['quality'];
        $visitor['crmLinkReason'] = $row['reason'];
        if ($row['quality'] !== CrmLinkCode::PERSON || (int) $row['found'] !== 1) {
            return;
        }
        $visitor['crmLink'] = [
            'code'           => $code,
            'type'           => $row['crm_type'],
            'name'           => $row['name'],
            'company'        => $row['company'],
            'title'          => $row['title'],
            'industry'       => $row['industry'],
            'city'           => $row['city'],
            'state'          => $row['state'],
            'status'         => $row['status'],
            'isClient'       => (bool) $row['is_client'],
            'lifecycleStage' => $row['lifecycle_stage'],
            'score'          => $row['score'] === null ? null : (int) $row['score'],
            'scoreBand'      => $row['score_band'],
            'owner'          => $row['owner'],
            'brand'          => $row['brand'],
            'sequence'       => $row['sequence'],
            'crmUrl'         => $row['crm_url'],
        ];
    }

    public function renderVisitorDetails($visitorDetails)
    {
        if (empty($visitorDetails['crmLinkQuality'])) {
            return [];
        }
        $view = new View('@AspendoraIdentity/_visitorDetails');
        $view->sendHeadersWhenRendering = false;
        $view->crm = $visitorDetails['crmLink'] ?? null;
        $view->quality = $visitorDetails['crmLinkQuality'];
        return [[15, $view->render()]];
    }

    public function initProfile($visits, &$profile)
    {
        $profile['crmLink'] = null;
    }

    public function handleProfileVisit($visit, &$profile)
    {
        // visits arrive newest first: keep the latest CRM details
        $crm = $visit->getColumn('crmLink');
        if (empty($profile['crmLink']) && !empty($crm)) {
            $profile['crmLink'] = $crm;
        }
    }
}
