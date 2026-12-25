<?php

/**
 * configbox:materials:sync — import parts from the part sources.
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The parts catalogue's import, for cron: every active source the way the schedule does it, or one
 * source on demand.
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class MaterialsSyncCommand extends AbstractConfigboxCommand
{

    protected function configure(): void
    {
        $this->setName('configbox:materials:sync');
        $this->addOption(
            'source',
            null,
            InputOption::VALUE_REQUIRED,
            'Only this part source (by id). Default: every active source, as the schedule runs them.'
        );

        $this->addOption(
            'mode',
            null,
            InputOption::VALUE_REQUIRED,
            'For one source: "full" (every part; what the source no longer delivers goes obsolete) or "incremental" (what changed). Default: full.'
        );

        $this->setDescription('Import parts from the part sources into the materials catalogue');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command imports the ERP's item master into the parts catalogue
through the configured part sources.

Without options it runs the schedule: every active source, incrementally where the adapter
supports it, and everything once a day - the same run the maintenance cleanup does on its own.
With --source it runs one source, fully or incrementally.

A full run that read the whole catalogue marks the parts the source no longer delivers as
obsolete; an incremental run never does, because it cannot see what disappeared. Parts are
never deleted - materials rows point at them. A part typed by hand is adopted when a source
delivers the same part number.

  <info>php %command.full_name%</info>                          the schedule
  <info>php %command.full_name% --source=3</info>               one source, every part
  <info>php %command.full_name% --source=3 --mode=incremental</info>

Exit codes:
  <info>0</info>  every source imported, or there is no active source
  <info>1</info>  a source failed (its record and the log carry the error), --source or --mode is wrong, or a
     mistyped option or a missing argument
  <info>2</info>  Bill of materials is not part of the CBX licence (one stderr line addon_required: bom)
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Materials: Part Sources');

        $source = $input->getOption('source');
        $mode = (string) ($input->getOption('mode') ?? 'full');

        if ($source !== null && !ctype_digit((string) $source)) {
            $io->error('--source takes a part source id.');

            return Command::FAILURE;
        }

        if (!in_array($mode, ['full', 'incremental'], true)) {
            $io->error('--mode is "full" or "incremental".');

            return Command::FAILURE;
        }

        try {
            $report = \ConfigboxCliHelper::syncPartSources($source === null ? null : (int) $source, $mode);
        } catch (\KenedoValidationException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        if (!$report) {
            $io->warning('No active part source. Add one under Materials > Part sources in the admin.');

            return Command::SUCCESS;
        }

        $rows = [];
        $failed = 0;

        foreach ($report as $entry) {
            $rows[] = [$entry['id'], $entry['title'], strtoupper($entry['status']), $entry['message']];
            if ($entry['status'] !== 'ok') {
                $failed++;
            }
        }

        $io->table(['Id', 'Source', 'Outcome', 'Result'], $rows);

        if ($failed) {
            $io->error($failed . ' source(s) failed. The source and the ConfigBox log carry the error.');

            return Command::FAILURE;
        }

        $io->success('Every source imported.');

        return Command::SUCCESS;
    }
}
