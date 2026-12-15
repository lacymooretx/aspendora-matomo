<?php

namespace Piwik\Plugins\AspendoraIdentity\Commands;

use Piwik\Container\StaticContainer;
use Piwik\Log\LoggerInterface;
use Piwik\Plugin\ConsoleCommand;
use Piwik\Plugins\AspendoraIdentity\CrmLinks;
use Piwik\Plugins\AspendoraIdentity\CrmLookupClient;

/**
 * Host cron runs this every 10 minutes (/etc/cron.d/aspendora-crm-links on docker-apps).
 * --dry-run classifies and prints, writes nothing and calls no lookup.
 */
class SyncCrmLinks extends ConsoleCommand
{
    protected function configure()
    {
        $this->setName('aspendora-identity:crm-links');
        $this->setDescription('Match CRM email-link clicks to CRM leads/contacts and tag the visits');
        $this->addRequiredValueOption('days', null, 'How many days of visits to (re)process', 3);
        $this->addNoValueOption('dry-run', null, 'Classify and print only; no writes, no CRM lookup');
    }

    protected function doExecute(): int
    {
        $input = $this->getInput();
        $out = $this->getOutput();
        $dry = (bool) $input->getOption('dry-run');
        $job = new CrmLinks(new CrmLookupClient(), StaticContainer::get(LoggerInterface::class), $dry);
        $res = $job->run((int) $input->getOption('days'));
        $counts = [];
        foreach ($res['visits'] as $v) {
            $counts[$v['quality']] = ($counts[$v['quality']] ?? 0) + 1;
            if ($dry || $out->isVerbose()) {
                $out->writeln(sprintf(
                    '%d site=%d code=%s via=%s %ss %dpv net=%s -> %s (%s)',
                    $v['idvisit'],
                    $v['idsite'],
                    $v['code'],
                    $v['source'],
                    $v['seconds'],
                    $v['pages'],
                    $v['network'] ?? '-',
                    $v['quality'],
                    $v['reason']
                ));
            }
        }
        ksort($counts);
        $out->writeln(sprintf(
            '<info>%s%d coded visits (%s); %d codes looked up; %d visits re-tagged; %d report days invalidated</info>',
            $dry ? 'DRY RUN: ' : '',
            count($res['visits']),
            implode(', ', array_map(fn($k, $n) => "$n $k", array_keys($counts), $counts)) ?: 'none',
            $res['looked_up'],
            $res['dims_changed'],
            $res['days_invalidated']
        ));
        return self::SUCCESS;
    }
}
