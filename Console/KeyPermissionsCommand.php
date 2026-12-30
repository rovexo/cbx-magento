<?php

/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 *
 * @copyright   Copyright Rovexo
 * @license     https://www.cbx-configurator.com/en/terms
 */

namespace Rovexo\Cbx\Console;

use Rovexo\CbxCore\Api\Keys\KeyCommands;
use Rovexo\CbxCore\Cbx;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `cbx:key:permissions` - lists the permissions a key can hold, and the presets.
 *
 * @since  4.2.0
 */
class KeyPermissionsCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('cbx:key:permissions');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'As JSON.');
        $this->setDescription('List the permissions a key can hold, the presets, and what the current key may do');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command prints the permissions a key can hold, from the same place that checks them.

  <info>bin/magento %command.name%</info>

A permission is <info>area:level</info>. Manage includes view, and no area includes another. The rights to decide, to price
quotes, to export personal data and to write PHP code are in no preset.

Exit codes:
  <info>0</info>  printed
  <info>1</info>  a mistyped option
  <info>3</info>  there is no key that works
HELP
        );
    }

    /**
     * @param   InputInterface   $input   The console input.
     * @param   OutputInterface  $output  The console output.
     *
     * @return  integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo();

        $descriptions = \ConfigboxApiTokenHelper::getScopeDescriptions();
        $presets      = \ConfigboxApiTokenHelper::getPresets();
        $held         = Cbx::get(KeyCommands::class)->getHeld();

        if ($input->getOption('json')) {
            $output->writeln(
                json_encode(['permissions' => $descriptions, 'presets' => $presets, 'held' => $held], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW
            );

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($descriptions as $permission => $description) {
            $rows[] = [$permission, in_array($permission, $held, true) ? 'yes' : '', wordwrap($description, 80, "\n")];
        }

        $io->table(['Permission', 'This key', 'What it allows'], $rows);

        $rows = [];

        foreach ($presets as $name => $preset) {
            $rows[] = [$name, wordwrap(implode(', ', $preset['scopes']), 100, "\n")];
        }

        $io->table(['Preset', 'Permissions'], $rows);

        return Command::SUCCESS;
    }
}
