<?php

namespace Piwik\Plugins\AspendoraCompanies\Commands;

use Piwik\Container\StaticContainer;
use Piwik\Log\LoggerInterface;
use Piwik\Plugin\ConsoleCommand;
use Piwik\Plugins\AspendoraCompanies\Alerts;
use Piwik\Plugins\AspendoraCompanies\Resolver;

class ResolveCompanies extends ConsoleCommand
{
    protected function configure()
    {
        $this->setName('aspendora-companies:resolve');
        $this->setDescription('Resolve visitor network prefixes to organizations; optionally send the hot-activity digest');
        $this->addRequiredValueOption('owners', null, 'How many unnamed networks to look up the owner of (backfill)', 100);
        $this->addRequiredValueOption('max-seconds', null, 'Stop starting new lookups after this long', 90);
        $this->addNoValueOption('send-digest', null, 'Also send the hot-activity email digest');
    }

    protected function doExecute(): int
    {
        $logger = StaticContainer::get(LoggerInterface::class);
        $input = $this->getInput();
        (new Resolver($logger))->run(max(0, (int) $input->getOption('owners')), max(1, (int) $input->getOption('max-seconds')));
        if ($input->getOption('send-digest')) {
            (new Alerts($logger))->send();
        }
        $this->getOutput()->writeln('<info>Company resolution finished</info>');
        return self::SUCCESS;
    }
}
