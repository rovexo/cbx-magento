<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:config:get` — read a ConfigBox setting value.
 *
 * Thin Magento wrapper over ConfigboxCliHelper::getConfig(). The `config:*` commands manage the same
 * values the ConfigBox Settings screen edits (ConfigboxModelAdminconfig); for the low-level internal
 * bookkeeping store use `configbox:sysvar:*`.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ConfigGetCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:config:get');
        $this->addArgument('key', InputArgument::REQUIRED, 'The setting name (see configbox:config:list).');
        $this->addOption(
            'language',
            'l',
            InputOption::VALUE_REQUIRED,
            'Language tag for a translatable setting, e.g. en-GB (defaults to the current language).'
        );
        $this->setDescription('Read a ConfigBox setting value');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command prints a ConfigBox setting's current value (raw, on stdout, so it
is scriptable).

  <info>bin/magento %command.name% weightunits</info>
  <info>bin/magento %command.name% blocktitle_cart --language=de-DE</info>

Use <info>configbox:config:list</info> to see the available settings and which are editable.

Exit codes:
  <info>0</info>  the value is printed (an empty line for an empty value)
  <info>1</info>  there is no such setting or it cannot be read, or a mistyped option or a missing argument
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
        $this->bootKenedo();

        $key      = (string)$input->getArgument('key');
        $language = (string)($input->getOption('language') ?? '');

        try {
            $value = \ConfigboxCliHelper::getConfig($key, $language);
        } catch (\Throwable $e) {
            (new SymfonyStyle($input, $output))->error($e->getMessage());

            return Command::FAILURE;
        }

        $output->writeln((string)$value, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
