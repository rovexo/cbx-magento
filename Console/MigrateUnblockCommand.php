<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:migrate:unblock` — clears the failed-update freeze so migrations can run again.
 *
 * When an update script throws, ConfigBox sets `failed_update_detected` and stops running migrations
 * entirely. That freeze is deliberate: after a failure the schema is in an unknown, half-migrated state,
 * and stacking further scripts on top of it turns a recoverable problem into an unrecoverable one. It is
 * also, by design, only an operator can lift it.
 *
 * This command is that lift. It first *explains* the block (which script failed, with what error, and
 * whether a run is currently in progress), then clears it. `--skip-version` additionally moves the
 * version pointer past a script that cannot be made to pass.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class MigrateUnblockCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:migrate:unblock');
        $this->addOption(
            'skip-version',
            null,
            InputOption::VALUE_REQUIRED,
            'Also move the version pointer to this version, so that script and everything below it counts '
            . 'as applied WITHOUT running. Only for a script whose effect is already in the schema.'
        );
        $this->addOption(
            'track',
            null,
            InputOption::VALUE_REQUIRED,
            'Which version pointer --skip-version applies to: "core" or "customization".',
            'core'
        );
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Report the block and what would be changed, then exit without changing anything.'
        );
        $this->setDescription('Clear the ConfigBox failed-update freeze so migrations can run again');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command lifts the freeze that a failed migration puts on the update system.

After an update script throws, ConfigBox sets <comment>failed_update_detected</comment> and refuses to run any further
migration — deliberately, because the schema is half-migrated and piling more scripts on top makes it
worse. Nothing clears that automatically.

Show what is blocking, without changing anything:

  <info>bin/magento %command.name% --dry-run</info>

Fix the cause first, then clear the freeze and apply:

  <info>bin/magento %command.name%</info>
  <info>bin/magento configbox:migrate</info>

If a script genuinely cannot be made to pass — its effect is already in the schema, or it does not apply
to this install — skip it by moving the version pointer. The script never runs:

  <info>bin/magento %command.name% --skip-version=3.6.2</info>

<comment>--skip-version is a loaded gun.</comment> Every script at or below that version is marked
applied. If the schema does not actually match, later migrations fail in more confusing ways. Prefer
fixing the script.

Related: <info>configbox:migrate --status</info> (what is pending), <info>configbox:migrate -v</info>
(full failure detail).

Exit codes:
  <info>0</info>  unblocked, nothing was blocked, a --dry-run, or you answered no at the prompt
  <info>1</info>  --track is not core or customization, the freeze could not be lifted (e.g. a malformed
     --skip-version), or a mistyped option or a missing argument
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
        $io->title('ConfigBox — Unblock Migrations');

        $this->bootKenedo(false);

        $skipVersion = $input->getOption('skip-version');
        $track       = $input->getOption('track');
        $dryRun      = (bool)$input->getOption('dry-run');

        if (!in_array($track, ['core', 'customization'], true)) {
            $io->error('--track must be "core" or "customization", got "' . $track . '".');

            return Command::FAILURE;
        }

        // Explain the current state before touching anything — half the value of this command is
        // telling the operator what they are about to clear.
        $status = \ConfigboxCliHelper::getMigrationStatus();

        $this->renderLines($io, \ConfigboxCliHelper::describeMigrationStatus($status));

        if ($status['lock_held']) {
            $io->warning(
                'A migration run is in progress right now (the update lock is held). Wait for it to finish '
                . 'before clearing anything — this is not a stuck state.'
            );
        }

        if (!$status['frozen'] && $skipVersion === null) {
            $io->success('Nothing to unblock: updates are not frozen.');

            return Command::SUCCESS;
        }

        // Show the failure detail from the log, so the operator can judge whether it is actually fixed.
        $log = \ConfigboxCliHelper::getUpgradeLogTail(20);

        if ($log['exists'] && $log['lines']) {
            $io->section('Migration log (tail) — ' . $log['path']);

            foreach ($log['lines'] as $line) {
                $io->text($line);
            }
        }

        if ($skipVersion !== null) {
            $io->warning(
                'About to set the ' . $track . ' version pointer to "' . $skipVersion . '". Every update '
                . 'script at or below that version will count as applied and will NEVER run. Only proceed '
                . 'if the schema already reflects what those scripts do.'
            );
        }

        if ($dryRun) {
            $io->note('--dry-run: nothing was changed.');

            return Command::SUCCESS;
        }

        // Confirm interactively; a non-interactive run (CI, deploy script) proceeds, since passing the
        // flags there is already an explicit decision.
        if ($input->isInteractive()) {
            $question = $skipVersion !== null
                ? 'Clear the freeze AND skip to version ' . $skipVersion . '?'
                : 'Clear the failed-update freeze?';

            if (!$io->confirm($question, false)) {
                $io->note('Aborted; nothing was changed.');

                return Command::SUCCESS;
            }
        }

        try {
            $result = \ConfigboxCliHelper::unblockMigrations(true, $skipVersion, $track);
        } catch (\Throwable $e) {
            $io->error('Could not unblock: ' . $e->getMessage());

            return Command::FAILURE;
        }

        if ($result['was_frozen']) {
            $io->text('Cleared the failed-update freeze'
                . (!empty($result['failed_script']) ? ' (failed script: ' . $result['failed_script'] . ')' : '') . '.');
        }

        if ($result['new_version'] !== null) {
            $io->text(sprintf(
                'Moved the %s version pointer: %s → %s.',
                $track,
                $result['previous_version'] !== null ? $result['previous_version'] : '(none)',
                $result['new_version']
            ));
        }

        $io->success('Migrations are unblocked.');
        $io->note('Now run: bin/magento configbox:migrate');

        return Command::SUCCESS;
    }
}
