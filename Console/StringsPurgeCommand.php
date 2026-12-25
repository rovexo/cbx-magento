<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:strings:purge` — removes translation rows whose owning record is gone.
 *
 * Thin Magento wrapper over ConfigboxCliHelper::getOrphanedStringStatus() / purgeOrphanedStrings().
 * Mirrors the Joomla wrapper (StringsPurgeCommand).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class StringsPurgeCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:strings:purge');
        $this->addOption(
            'status',
            null,
            InputOption::VALUE_NONE,
            'Report the orphaned rows per string type and exit without deleting anything.'
        );
        $this->setDescription('Remove translation rows whose record no longer exists');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command removes rows from #__configbox_strings whose owning record
has been deleted.

A translatable field's text is stored in that table against the record's id. Deleting a record
through its model removes them too; anything that deletes the row directly with SQL leaves them
behind, where they are re-read by the translation cache on every render.

Which string types are checked is derived from the models — every translatable property's langType,
paired with its own table and key. A type no model claims is reported and left alone: without a
known owner an orphan cannot be identified.

  <info>bin/magento %command.name% --status</info>   report what would be removed
  <info>bin/magento %command.name%</info>            remove it

Exit codes:
  <info>0</info>  done, also when there was nothing to remove and with --status (which only reports)
  <info>1</info>  A mistyped option or a missing argument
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

        $io->title('ConfigBox — Orphaned Translation Rows');

        $status = \ConfigboxCliHelper::getOrphanedStringStatus();

        if ($status['unmapped']) {
            $io->note(
                'String type(s) ' . implode(', ', $status['unmapped']) . ' are not claimed by any model, '
                . 'so their rows cannot be checked and are left untouched.'
            );
        }

        if (!$status['orphans']) {
            $io->success('No orphaned translation rows.');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($status['types'] as $type) {
            $rows[] = [$type['type'], $type['owner'], $type['rows'], $type['orphans']];
        }

        $io->table(['Type', 'Owner', 'Rows', 'Orphaned'], $rows);

        if ($input->getOption('status')) {
            $io->warning($status['orphans'] . ' orphaned row(s). Run without --status to remove them.');

            return Command::SUCCESS;
        }

        $result = \ConfigboxCliHelper::purgeOrphanedStrings();

        $io->success($result['deleted'] . ' orphaned translation row(s) removed; caches purged.');

        return Command::SUCCESS;
    }
}
