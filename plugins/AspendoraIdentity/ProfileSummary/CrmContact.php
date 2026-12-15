<?php

namespace Piwik\Plugins\AspendoraIdentity\ProfileSummary;

use Piwik\Piwik;
use Piwik\Plugins\Live\ProfileSummary\ProfileSummaryAbstract;
use Piwik\View;

/** Visitor profile box: the CRM lead/contact behind a CRM email-link click. */
class CrmContact extends ProfileSummaryAbstract
{
    public function getName()
    {
        return Piwik::translate('AspendoraIdentity_CrmProfileTitle');
    }

    public function render()
    {
        if (empty($this->profile['crmLink'])) {
            return '';
        }
        $view = new View('@AspendoraIdentity/_profileSummary.twig');
        $view->crm = $this->profile['crmLink'];
        return $view->render();
    }

    public function getOrder()
    {
        return 5;
    }
}
