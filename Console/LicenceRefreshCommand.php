<?php

/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * configbox:licence:refresh - the day's licence check from cron (scheduled job licence_refresh).
 *
 * Thin wrapper; the work is ConfigboxCliHelper::refreshLicence().
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-14, CLI parity).
class LicenceRefreshCommand extends AbstractConfigboxCommand
{
    protected function configure(): void
    {
        $this->setName('configbox:licence:refresh');
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Check now, even when today\'s check already succeeded.');
        $this->setDescription('Check the CBX licence with the licence server (once a day; --force for now)');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command runs the day's licence check: it asks the licence server for
this site's entitlement and stores it when its signature verifies. Without <info>--force</info> it
does nothing when today's check already succeeded (one check per UTC day), or when the last failed
attempt is less than an hour ago.

A failed check changes nothing: the stored entitlement keeps applying, and the failure is logged.
Schedule it hourly so a shop without visitors is checked too. Pass HTTP_HOST - the entitlement is
bound to the site's address:

  <info>HTTP_HOST=shop.example.com bin/magento %command.name%</info>
  <info>HTTP_HOST=shop.example.com bin/magento %command.name% --force</info>

Exit codes:
  <info>0</info>  checked, not due, or not ready yet (NOT_READY - nothing was sent)
  <info>1</info>  the check failed (the stored entitlement keeps applying)
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->bootKenedo();

        $io = new SymfonyStyle($input, $output);
        $io->title('CBX — Licence check');

        $result = \ConfigboxCliHelper::refreshLicence((bool) $input->getOption('force'));

        // Not ready (no licence key yet) is no failed check - cron must not fail on a fresh install. As on Joomla.
        if ($result['code'] === 'NOT_READY') {
            $io->warning($result['code'] . ': ' . $result['message']);

            return Command::SUCCESS;
        }

        if (!$result['ok']) {
            $io->error($result['code'] . ': ' . $result['message']);

            return Command::FAILURE;
        }

        $io->success($result['message']);

        return Command::SUCCESS;
    }
}
