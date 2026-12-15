<?php

namespace Piwik\Plugins\AspendoraIdentity;

use Piwik\Updater;
use Piwik\Updates as PiwikUpdates;

/** CRM link clicks: adds aspendora_crm_link and aspendora_crm_visit (idempotent). */
class Updates_1_2_0 extends PiwikUpdates
{
    public function doUpdate(Updater $updater)
    {
        AspendoraIdentity::createCrmTables();
    }
}
