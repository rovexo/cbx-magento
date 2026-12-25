<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:vatids:recheck` — asks VIES again about the VAT IDs it did not answer for.
 *
 * Thin Magento wrapper over ConfigboxVatIdValidation::recheckPending(). Magento's cron already runs the job hourly
 * (ConfigboxScheduledJobsHelper::runDue('magento-cron')); the command is for a run by hand or a cron of its own.
 * Mirrors the Joomla wrapper (VatIdsRecheckCommand).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class VatIdsRecheckCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:vatids:recheck');
        $this->setDescription('Check the VAT IDs of quotes and orders again whose VIES check got no answer');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Ask about at most this many VAT IDs in one run', '50');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command asks the EU's VIES service again about the VAT IDs of quotes and orders
of the last 60 days whose check found VIES unavailable, and records the answer on them. Their tax stays as it
was: an order charged VAT because the VAT ID could not be verified keeps its VAT. Magento's cron runs it hourly
already; run it by hand with:

  <info>bin/magento %command.name%</info>

Exit codes:
  <info>0</info>  done, also when nothing was due
  <info>1</info>  the run failed
HELP
        );
    }

    /**
     * Executes the command.
     *
     * @param InputInterface  $input  The console input.
     * @param OutputInterface $output The console output.
     *
     * @return int The command exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('CBX — VAT ID re-check');

        $this->bootKenedo();

        try {
            $report = \ConfigboxVatIdValidation::recheckPending((int)$input->getOption('limit'));
        } catch (\Throwable $e) {
            $io->error('The re-check failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf(
            '%d VAT ID(s) asked about for %d document(s): %d valid, %d invalid, %d still without an answer.',
            $report['checked'],
            $report['documents'],
            $report['valid'],
            $report['invalid'],
            $report['unavailable']
        ));

        return Command::SUCCESS;
    }
}
