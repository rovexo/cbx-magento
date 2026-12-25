<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:migrate` — applies outstanding ConfigBox migration (update) scripts.
 *
 * Thin Magento wrapper over ConfigboxCliHelper::applyMigrations(), which delegates to the self-guarding
 * ConfigboxUpdateHelper::applyUpdates() (fresh install, core + customization update tracks, version
 * bookkeeping in #__configbox_system_vars).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class MigrateCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:migrate');
        $this->addOption(
            'clear-failed-flag',
            null,
            InputOption::VALUE_NONE,
            'Clear a stuck "failed update" flag from a previous failed run before applying updates.'
        );
        $this->addOption(
            'status',
            null,
            InputOption::VALUE_NONE,
            'Report which migrations are outstanding and exit without applying anything.'
        );
        $this->setDescription('Apply outstanding ConfigBox migration scripts');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command applies every ConfigBox update script that has not run yet, for
both the core track and the customization track, and records the installed version in
#__configbox_system_vars. It is safe to run repeatedly — already-applied scripts are skipped.

  <info>bin/magento %command.name%</info>

ConfigBox tracks its own schema version in #__configbox_system_vars, so Magento's
<info>setup:db:status</info> says nothing about whether ConfigBox migrations are outstanding. Use
<info>--status</info> to see what is pending without applying anything:

  <info>bin/magento %command.name% --status</info>

If a previous update failed, ConfigBox freezes further updates behind a <comment>failed_update_detected</comment>
flag. Fix the cause, then re-run with <info>--clear-failed-flag</info> to clear it and proceed:

  <info>bin/magento %command.name% --clear-failed-flag</info>

Or lift the freeze as its own, explained step with <info>configbox:migrate:unblock</info> (shows which script
failed and why, prompts before clearing; <info>--dry-run</info> to only look).

When a script fails, this command prints the failing script, the exception chain and the tail of the
migration log (<comment>var/log/configbox/configbox_upgrade_errors.log</comment>). Add <info>-v</info> for
the full stack trace.

Exit codes:
  <info>0</info>  applied, or nothing was pending (with --status: nothing is pending)
  <info>1</info>  a script failed, updates are frozen, another process holds the update lock, with --status
     something is pending or frozen, or a mistyped option or a missing argument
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
            $io->title('ConfigBox — Migration Status');

            $status = \ConfigboxCliHelper::getMigrationStatus();
            $this->renderLines($io, \ConfigboxCliHelper::describeMigrationStatus($status));

            // Non-zero when work is outstanding, so CI and deploy scripts can gate on it.
            $pending = count($status['pending_core']) + count($status['pending_customization']);

            return ($pending || $status['frozen'] || $status['fresh_install']) ? Command::FAILURE : Command::SUCCESS;
        }

        $io->title('ConfigBox — Apply Migrations');

        try {
            $result = \ConfigboxCliHelper::applyMigrations((bool)$input->getOption('clear-failed-flag'));
        } catch (\Throwable $e) {
            $this->reportFailure($io, $output, $e);

            return Command::FAILURE;
        }

        $this->renderLines($io, \ConfigboxCliHelper::describeMigrationResult($result));

        return $result['ran'] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Prints everything useful about a migration that threw.
     *
     * A migration failure is the one moment where terse output costs the most: the schema is now
     * half-migrated, further updates are frozen, and the operator needs to know which script broke and
     * why — not just the outermost exception message.
     *
     * @param SymfonyStyle    $io     The output style.
     * @param OutputInterface $output The raw output (consulted for verbosity).
     * @param \Throwable      $e      The failure.
     *
     * @return void
     */
    private function reportFailure(SymfonyStyle $io, OutputInterface $output, \Throwable $e): void
    {
        $info = \ConfigboxCliHelper::getMigrationFailureDiagnostics($e);

        if (!empty($info['failed_script'])) {
            $io->error('Migration script "' . $info['failed_script'] . '" failed: ' . $e->getMessage());
        } else {
            $io->error('A migration failed: ' . $e->getMessage());
        }

        // The innermost exception usually carries the real cause (the DB error); the outer one is
        // often a generic wrapper.
        if (count($info['exception']) > 0) {
            $io->section('Exception chain');

            foreach ($info['exception'] as $depth => $frame) {
                $io->text(sprintf(
                    '%s%s: %s',
                    $depth > 0 ? str_repeat('  ', $depth) . '↳ caused by ' : '',
                    $frame['class'],
                    $frame['message']
                ));
                $io->text(sprintf('%s  at %s:%d', str_repeat('  ', $depth), $frame['file'], $frame['line']));
            }
        }

        if ($output->isVerbose()) {
            $io->section('Stack trace');
            $io->text($info['trace']);
        } else {
            $io->note('Re-run with -v for the stack trace.');
        }

        if ($info['log']['exists'] && $info['log']['lines']) {
            $io->section('Migration log (tail) — ' . $info['log']['path']);

            foreach ($info['log']['lines'] as $line) {
                $io->text($line);
            }
        } elseif (!$info['log']['exists']) {
            $io->note('No migration log yet at ' . $info['log']['path']);
        }

        $io->note(
            'Updates are now FROZEN (failed_update_detected) so nothing runs on a half-migrated schema. '
            . 'Fix the cause, then: configbox:migrate:unblock'
        );
    }
}
