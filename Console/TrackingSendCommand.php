<?php

/**
 * configbox:tracking:send — report the waiting conversion events to Google Analytics or the store's server container.
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * ConfigboxTracking::sendQueued(), on demand. Magento's own cron runs the same as the scheduled job `tracking_send`
 * (Cron/RunDueJobs.php), so a store needs no crontab line for it.
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-24, conversion tracking).
class TrackingSendCommand extends AbstractConfigboxCommand
{

    protected function configure(): void
    {
        $this->setName('configbox:tracking:send');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Send at most this many events in one run.', '200');
        $this->setDescription('Send the conversion events that are waiting to Google Analytics or your server container');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command sends the conversion events that wait for the store's server: purchases,
refunds and, where the server reports everything, each step of a visitor. It does nothing while the browser reports to
Google Analytics. Magento's cron (bin/magento cron:run) already sends them as the scheduled job "Conversion events";
run this to send them now:

  <info>php bin/magento %command.name%</info>

Exit codes:
  <info>0</info>  done, also when nothing was due
  <info>1</info>  the run failed, or --limit is not a number
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Conversion events');

        $limit = (string) $input->getOption('limit');

        if (!ctype_digit($limit)) {
            $io->error('--limit takes a number.');

            return Command::FAILURE;
        }

        try {
            $report = \ConfigboxTracking::sendQueued((int) $limit);
        } catch (\Throwable $e) {
            $io->error('Sending failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('%d event(s) sent, %d not accepted.', $report['sent'], $report['failed']));

        return Command::SUCCESS;
    }
}
