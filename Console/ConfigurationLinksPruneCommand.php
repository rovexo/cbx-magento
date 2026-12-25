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
 * `configbox:configurationlinks:prune` — tidies up the short links to a configuration whose time is up: the scheduled job
 * `configuration_links_prune` (ConfigboxScheduledJobsHelper), recorded as a console run. Magento's cron runs the same job
 * through runDue(), so a store needs no crontab line of its own for it.
 *
 * @since  3.8.790
 */
// Ported from cbx-joomla's wrapper of the same name (2026-12-25, CLI parity).
class ConfigurationLinksPruneCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:configurationlinks:prune');
        $this->setDescription('Tidy up the short links to a configuration whose time is up');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command empties the short links to a configuration that have expired - they no
longer hold the selections, and the uploaded files only they named are left to the upload sweep - and removes the
links that expired more than a year ago. Until then an expired link still leads to its product.

Magento's cron runs it hourly as ConfigBox's scheduled job, and the routine cleanup does the same while people visit
the site. Run it by hand to tidy up now:

  <info>bin/magento %command.name%</info>

Exit codes:
  <info>0</info>  done, also when nothing had expired
  <info>1</info>  the run failed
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
        $io->title('CBX — Expired short links');
        $this->bootKenedo();

        try {
            $report = \ConfigboxScheduledJobsHelper::run(
                \ConfigboxScheduledJobsHelper::JOB_CONFIGURATION_LINKS_PRUNE,
                \ConfigboxScheduledJobsHelper::TRIGGER_CONSOLE
            );
        } catch (\Throwable $e) {
            $io->error('Tidying up the short links failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        if ($report === null) {
            $io->success('Nothing to do: this store does not need the job.');
            return Command::SUCCESS;
        }

        $io->success(sprintf(
            '%d short link(s) expired and emptied, %d expired more than a year ago removed.',
            (int) ($report['expired'] ?? 0),
            (int) ($report['removed'] ?? 0)
        ));

        return Command::SUCCESS;
    }
}
