<?php

/**
 * configbox:uploads:sweep — remove the upload files no stored selection names any more.
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The on-demand and the look-first way to run the sweep the maintenance cleanup runs on its schedule.
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class UploadsSweepCommand extends AbstractConfigboxCommand
{

    protected function configure(): void
    {
        $this->setName('configbox:uploads:sweep');
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Report the files that would be removed and exit without removing anything.'
        );

        $this->addOption(
            'min-age',
            null,
            InputOption::VALUE_REQUIRED,
            'Keep files modified within this many hours, whatever the references say (default: 24).'
        );

        $this->setDescription('Remove the upload files no cart position, order or session names any more');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command removes files from the upload folder
(data/customer/public/file_uploads) that no stored selection names any more.

An upload question keeps the customer's file there and a record naming its path as the selection.
The file follows its cart position - copied with a copied line, deleted with a removed one - but a
configuration that is never finished keeps its selections in the session only, which expires, and
every install that ran before those hooks existed carries the files of every position removed since
it went live.

A file counts as referenced when its name appears in the configuration rows of positions in carts,
in the frozen order configurations, or in the session store. Files younger than the grace period
(one day) are never removed: a file lands on disk in the request that uploads it and is named in the
session only when that request ends.

The maintenance cleanup runs the same sweep on its schedule.

  <info>php %command.full_name% --dry-run</info>        report what would be removed
  <info>php %command.full_name%</info>                  remove it
  <info>php %command.full_name% --min-age=2</info>      keep only files younger than two hours

Exit codes:
  <info>0</info>  removed, nothing to remove, or a --dry-run
  <info>1</info>  --min-age is not a number of hours, some files could not be deleted (check the folder
     permissions), or a mistyped option or a missing argument
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Orphaned Upload Files');

        $dryRun = (bool) $input->getOption('dry-run');
        $minAge = $input->getOption('min-age');

        if ($minAge !== null && (!is_numeric($minAge) || (float) $minAge < 0)) {
            $io->error('--min-age takes a number of hours, 0 or more.');

            return Command::FAILURE;
        }

        $report = \ConfigboxCliHelper::sweepOrphanedUploads($dryRun, $minAge === null ? null : (int) $minAge);

        $io->writeln('Folder       : ' . $report['dir']);
        $io->writeln('Files        : ' . $report['scanned']);
        $io->writeln('Referenced   : ' . $report['referenced'] . ' (named by a cart position, an order or a session)');
        $io->writeln('Too young    : ' . $report['kept_young'] . ' (within the grace period, left alone)');
        $io->writeln('Orphans      : ' . $report['orphans'] . ' (' . number_format($report['bytes']) . ' bytes)');
        $io->newLine();

        if (!$report['orphans']) {
            $io->success('No orphaned upload files.');

            return Command::SUCCESS;
        }

        $shown = array_slice($report['orphan_files'], 0, 25);
        $io->listing($shown);

        if (count($report['orphan_files']) > count($shown)) {
            $io->writeln('… and ' . (count($report['orphan_files']) - count($shown)) . ' more.');
            $io->newLine();
        }

        if ($dryRun) {
            $io->warning($report['orphans'] . ' orphaned file(s). Run without --dry-run to remove them.');

            return Command::SUCCESS;
        }

        if ($report['removed'] < $report['orphans']) {
            $io->warning($report['removed'] . ' of ' . $report['orphans'] . ' orphaned file(s) removed; the rest could not be deleted - check the folder\'s permissions.');

            return Command::FAILURE;
        }

        $io->success($report['removed'] . ' orphaned upload file(s) removed.');

        return Command::SUCCESS;
    }
}
