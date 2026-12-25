<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:strings:check` — fails when two translatable fields share a language type.
 *
 * Thin Magento wrapper over ConfigboxCliHelper::getLangTypeClashes() / describeLangTypeClashes(): the
 * decision and the wording live there, so the Joomla, WordPress and Magento commands say the same thing.
 * Mirrors the Joomla wrapper (StringsCheckCommand).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class StringsCheckCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:strings:check');
        $this->addOption(
            'list',
            null,
            InputOption::VALUE_NONE,
            'Also list every language type in use and the field it belongs to.'
        );
        $this->setDescription('Check that every translatable field has a language type of its own');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command loads every model of the component and of the customization
folder, reads its fields (getProperties(), a store's own fields included) and collects the language
type (langType) of each translatable one.

A translatable text is stored in #__configbox_strings under its field's language type and the record's
id. Two fields with one type write into the same rows wherever their records' ids meet, and saving one
deletes or overwrites the other. Each translatable field needs a type of its own.

  <info>bin/magento %command.name%</info>          fail on a type two fields share
  <info>bin/magento %command.name% --list</info>   and list every type in use

Exit codes:
  <info>0</info>  every translatable field has a type of its own
  <info>1</info>  a type is shared by two or more fields (named in the output), or a mistyped option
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

        $io->title('ConfigBox — Language Types of the Translatable Fields');

        $result = \ConfigboxCliHelper::getLangTypeClashes();

        $this->renderLines(
            $io,
            \ConfigboxCliHelper::describeLangTypeClashes($result, (bool) $input->getOption('list'))
        );

        return $result['clashes'] ? Command::FAILURE : Command::SUCCESS;
    }
}
