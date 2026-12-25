<?php

/**
 * configbox:agentlog:prune — remove the agent activity entries the store no longer keeps.
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The on-demand and the look-first way to run the pruning the maintenance cleanup runs on its schedule.
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class AgentLogPruneCommand extends AbstractConfigboxCommand
{

    protected function configure(): void
    {
        $this->setName('configbox:agentlog:prune');
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Report how many entries would be removed and exit without removing anything.'
        );

        $this->addOption(
            'days',
            null,
            InputOption::VALUE_REQUIRED,
            'Keep entries of the last this many days instead of what the settings say (0 = keep everything).'
        );

        $this->addOption(
            'detail-days',
            null,
            InputOption::VALUE_REQUIRED,
            'Keep the finest entries (single selections, previews, reads) this many days instead of what the settings say (0 = as long as the rest).'
        );

        $this->setDescription('Remove the agent activity entries that are older than the store keeps them');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command removes entries from the agent activity log - the list of
what AI assistants did in this store, which the back office reads under "Agent activity" and each
customer reads in their account.

How long entries are kept is a store setting (Settings, group "Customers' AI Assistants"):

  Keep agent activity for this many days                           default 90, 0 = for good
  Keep single selections and what was looked at for this many days default 14, 0 = as long as the rest

The finest entries are never kept longer than the rest. Quotes and orders are not touched: the log
is a record of what was done, not the documents themselves.

The maintenance cleanup runs the same pruning on its schedule, so a store normally needs no cron
entry for this. Run it by hand after shortening the retention, or with <info>--dry-run</info> to see what a
setting would remove.

  <info>php %command.full_name% --dry-run</info>                 report what would be removed
  <info>php %command.full_name%</info>                           remove it
  <info>php %command.full_name% --days=30</info>                 keep the last 30 days, this once
  <info>php %command.full_name% --days=0 --detail-days=7</info>  keep everything but the finest entries past a week

Exit codes:
  <info>0</info>  done, also when there was nothing to remove and with --dry-run
  <info>1</info>  --days or --detail-days is not a whole number, the entries could not be removed, or a mistyped
     option or a missing argument
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Agent Activity');

        $dryRun = (bool) $input->getOption('dry-run');
        $days = $input->getOption('days');
        $detailDays = $input->getOption('detail-days');

        foreach (['days' => $days, 'detail-days' => $detailDays] as $name => $value) {
            if ($value !== null && !ctype_digit((string) $value)) {
                $io->error('--' . $name . ' takes a whole number of days, 0 or more.');

                return Command::FAILURE;
            }
        }

        try {
            $report = \ConfigboxCliHelper::pruneAgentLog(
                $dryRun,
                $days === null ? null : (int) $days,
                $detailDays === null ? null : (int) $detailDays
            );
        } catch (\Throwable $e) {
            $io->error('The agent activity could not be pruned: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->writeln('Kept for        : ' . ($report['days'] ? $report['days'] . ' days' : 'good (no limit)'));
        $io->writeln('Finest entries  : ' . ($report['detailDays'] ? $report['detailDays'] . ' days' : 'as long as the rest'));
        $io->writeln('Past the limit  : ' . $report['expired']);
        $io->writeln('Finest, past it : ' . $report['expiredDetail']);
        $io->newLine();

        $due = $report['expired'] + $report['expiredDetail'];

        if (!$due) {
            $io->success('Nothing to remove. ' . $report['remaining'] . ' entries in the log.');

            return Command::SUCCESS;
        }

        if ($dryRun) {
            $io->warning($due . ' entr' . ($due === 1 ? 'y' : 'ies') . ' would be removed. Run without --dry-run to remove them.');

            return Command::SUCCESS;
        }

        $io->success($report['removed'] . ' entr' . ($report['removed'] === 1 ? 'y' : 'ies') . ' removed, ' . $report['remaining'] . ' kept.');

        return Command::SUCCESS;
    }
}
