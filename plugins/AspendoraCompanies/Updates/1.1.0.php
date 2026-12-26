<?php

namespace Piwik\Plugins\AspendoraCompanies;

use Piwik\Updater;
use Piwik\Updates as PiwikUpdates;

/** Adds aspendora_ip_org.asn_org, the registered owner of networks without a usable name (idempotent). */
class Updates_1_1_0 extends PiwikUpdates
{
    public function doUpdate(Updater $updater)
    {
        AspendoraCompanies::addOwnerColumn();
    }
}
