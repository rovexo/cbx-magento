<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:config:list` — list all ConfigBox settings with type, editability and current value.
 *
 * Thin Magento wrapper over ConfigboxCliHelper::listConfig().
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ConfigListCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:config:list');
        $this->addOption(
            'language',
            'l',
            InputOption::VALUE_REQUIRED,
            'Language tag for translatable values, e.g. en-GB (defaults to the current language).'
        );
        $this->addOption(
            'editable-only',
            null,
            InputOption::VALUE_NONE,
            'Show only settings that can be set from the CLI.'
        );
        $this->setDescription('List all ConfigBox settings (type, editability, current value)');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command lists every ConfigBox setting with its type, whether it is
editable from the CLI (and if not, why), and its current value.

  <info>bin/magento %command.name%</info>
  <info>bin/magento %command.name% --editable-only --language=de-DE</info>

Editable settings (scalar string/boolean/dropdown/join, or translatable) can be changed with
<info>configbox:config:set</info>. Non-editable rows are layout, sub-listings, multi-select, file-backed,
or hidden settings — manage those in the admin UI.

Exit codes:
  <info>0</info>  the list is printed
  <info>1</info>  the settings could not be read, or a mistyped option or a missing argument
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
        $io->title('ConfigBox — Settings');

        $this->bootKenedo();

        $language     = (string)($input->getOption('language') ?? '');
        $editableOnly = (bool)$input->getOption('editable-only');

        try {
            $settings = \ConfigboxCliHelper::listConfig($language);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $rows = [];

        foreach ($settings as $setting) {
            if ($editableOnly && !$setting['editable']) {
                continue;
            }

            $value = (string)$setting['value'];

            if (mb_strlen($value) > 60) {
                $value = mb_substr($value, 0, 57) . '...';
            }

            $rows[] = [
                $setting['name'],
                $setting['type'],
                $setting['editable'] ? 'yes' : 'no (' . $setting['reason'] . ')',
                $value,
            ];
        }

        $io->table(['Setting', 'Type', 'Editable', 'Value'], $rows);
        $io->writeln(sprintf(' %d setting(s) shown.', count($rows)));

        return Command::SUCCESS;
    }
}
