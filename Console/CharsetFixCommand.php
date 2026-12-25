<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:charset` — converts ConfigBox tables to the target character set / collation
 * (ConfigboxUpdateHelper::TARGET_COLLATION, currently utf8mb4_unicode_ci).
 *
 * Thin Magento wrapper over ConfigboxCliHelper::convertCharset(); the same conversion the admin
 * dashboard's "Database Character Set" fixer page performs, but in one bounded CLI run with a progress
 * bar. Mirrors the Joomla and WordPress charset commands one for one.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CharsetFixCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:charset');
        $this->addOption(
            'status',
            null,
            InputOption::VALUE_NONE,
            'Report which tables are not on the target character set and exit without changing anything.'
        );
        $this->setDescription('Convert ConfigBox tables to the recommended character set / collation');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command converts every ConfigBox table that is not already on the
recommended character set and collation (utf8mb4 / utf8mb4_unicode_ci) using
<comment>ALTER TABLE ... CONVERT TO CHARACTER SET</comment>. It is safe to re-run — already-converted
tables are skipped.

  <info>bin/magento %command.name%</info>

Use <info>--status</info> to list the non-conforming tables without changing anything (non-zero exit
when any are found, so deploy scripts can gate on it):

  <info>bin/magento %command.name% --status</info>

Why: utf8mb4 stores the full range of Unicode (utf8mb3 cannot hold 4-byte characters), and a single
collation across all ConfigBox tables avoids "illegal mix of collations" errors in queries that join
them. This is the CLI equivalent of the ConfigBox dashboard's "Database Character Set" fixer page.

Exit codes:
  <info>0</info>  converted, or every table was already right (with --status: every table is right)
  <info>1</info>  a conversion failed, with --status at least one table is not on the recommended set, or a
     mistyped option or a missing argument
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

        $this->bootKenedo(false);

        if ($input->getOption('status')) {
            $io->title('ConfigBox — Character Set Status');

            $status = \ConfigboxCliHelper::getCharsetStatus();
            $this->renderLines($io, \ConfigboxCliHelper::describeCharsetStatus($status));

            // Non-zero when any table is off-target, so CI / deploy scripts can gate on it.
            return count($status['nonConforming']) ? Command::FAILURE : Command::SUCCESS;
        }

        $io->title('ConfigBox — Convert Character Set');

        $status = \ConfigboxCliHelper::getCharsetStatus();
        $pending = count($status['nonConforming']);

        if ($pending === 0) {
            $io->success('All ' . $status['totalTables'] . ' ConfigBox tables are already on ' . $status['target'] . ' - nothing to convert.');

            return Command::SUCCESS;
        }

        $io->text('Converting ' . $pending . ' table(s) to ' . $status['target'] . ' …');
        $io->progressStart($pending);

        try {
            $result = \ConfigboxCliHelper::convertCharset(
                function ($table, $done, $total) use ($io) {
                    $io->progressAdvance();
                }
            );
        } catch (\Throwable $e) {
            $io->progressFinish();
            $io->error('Character set conversion failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->progressFinish();
        $this->renderLines($io, \ConfigboxCliHelper::describeCharsetResult($result));

        return Command::SUCCESS;
    }
}
