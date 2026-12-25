<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:sysvar:list` — list all ConfigBox system-vars.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class SysvarListCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:sysvar:list');
        $this->setDescription('List all ConfigBox system-vars');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command lists every key/value in the ConfigBox system-vars store.

  <info>bin/magento %command.name%</info>

Exit codes:
  <info>0</info>  the list is printed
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
        $io->title('ConfigBox — System Vars');

        $this->bootKenedo();

        $vars = \ConfigboxCliHelper::listSystemVars();

        if (!$vars) {
            $io->note('No system-vars are set.');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($vars as $key => $value) {
            if (mb_strlen((string)$value) > 80) {
                $value = mb_substr((string)$value, 0, 77) . '...';
            }

            $rows[] = [$key, $value];
        }

        $io->table(['Key', 'Value'], $rows);

        return Command::SUCCESS;
    }
}
