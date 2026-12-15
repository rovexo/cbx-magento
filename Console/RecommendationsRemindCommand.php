<?php

/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 *
 * @copyright   Copyright Rovexo
 * @license     https://www.configbox.at/en/license
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:recommendations:remind` — the daily reminders about recommendations.
 *
 * Overdue recommendations to whoever works on them and to the supervisor, the new ones as a daily
 * list, and vendor items marked for review while the relay is off. Its own scheduled job
 * (ConfigboxScheduledJobsHelper::JOB_RECOMMENDATION_REMINDERS) since the reminders used to run only
 * at the end of the review of the assistant conversations - a store without the assistant sent none.
 * Meant for cron, hourly: a recommendation is reminded of once a day and the list goes out once a
 * day, so more runs send nothing twice.
 *
 * @since  3.8.29
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-14, CLI parity).
class RecommendationsRemindCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:recommendations:remind');
        $this->setDescription('Send the daily reminders about recommendations (past their deadline, and the new ones)');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command sends the reminders about recommendations: each person their
recommendations past the deadline, the supervisor everybody's, and the daily list of new ones. Run it
from cron every hour - each recommendation is reminded of at most once a day, and the list goes out
once a day, so running it more often sends nothing twice:

  <info>bin/magento %command.name%</info>

It does not need the AI assistant to be switched on.

Exit codes:
  <info>0</info>  done, also when there was nothing to send
  <info>1</info>  the run failed
  <info>2</info>  AI agents, procurement and API is not part of the CBX licence (one stderr line addon_required: ai)
HELP
        );
    }

    /**
     * Executes the command.
     *
     * @param   InputInterface   $input   The console input.
     * @param   OutputInterface  $output  The console output.
     *
     * @return  integer  The command exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('CBX — Reminders about recommendations');

        $this->bootKenedo();

        try {
            $result = \ConfigboxScheduledJobsHelper::runRecommendationReminders(\ConfigboxScheduledJobsHelper::TRIGGER_CONSOLE);
        } catch (\Throwable $e) {
            $io->error('The reminders failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Sent: %d reminder(s) to the people working on recommendations, %d to the supervisor, %d daily list(s) of new ones.',
            $result['assignees'],
            $result['supervisor'],
            $result['digest']
        ));

        return Command::SUCCESS;
    }
}
