<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:config:set` — set a ConfigBox setting, validated exactly as a UI save.
 *
 * The value is applied through `ConfigboxModelAdminconfig`: the full settings record is loaded, the one
 * field is overlaid, the model's `validateData()` runs (the same validation the admin form runs), then
 * the record is stored. For a translatable setting, `--language` selects the language written (other
 * languages are preserved). Only editable scalar/translatable settings can be set — see
 * `configbox:config:list`.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ConfigSetCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:config:set');
        $this->addArgument('key', InputArgument::REQUIRED, 'The setting name (see configbox:config:list).');
        $this->addArgument('value', InputArgument::REQUIRED, 'The new value.');
        $this->addOption(
            'language',
            'l',
            InputOption::VALUE_REQUIRED,
            'Language tag for a translatable setting, e.g. en-GB (defaults to the current language).'
        );
        $this->setDescription('Set a ConfigBox setting (validated exactly like a UI save)');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command sets a ConfigBox setting. The value is validated through the same
model validation the admin form uses; if validation fails the command reports the errors and changes
nothing.

  <info>bin/magento %command.name% weightunits kg</info>
  <info>bin/magento %command.name% blocktitle_cart "Warenkorb" --language=de-DE</info>

Only editable settings can be set (scalar string/boolean/dropdown/join, or translatable). Layout,
sub-listing, multi-select, file and hidden settings are rejected — run
<info>configbox:config:list</info> to see which settings are editable.

Exit codes:
  <info>0</info>  the setting is saved
  <info>1</info>  there is no such setting, it cannot be set from the CLI, or the value did not pass the check -
     nothing was changed; or a mistyped option or a missing argument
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

        $this->bootKenedo();

        $key      = (string)$input->getArgument('key');
        $value    = (string)$input->getArgument('value');
        $language = (string)($input->getOption('language') ?? '');

        try {
            \ConfigboxCliHelper::setConfig($key, $value, $language);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $label = $language ? ($key . ' [' . $language . ']') : $key;
        $io->success('Set setting "' . $label . '" = "' . $value . '".');

        return Command::SUCCESS;
    }
}
