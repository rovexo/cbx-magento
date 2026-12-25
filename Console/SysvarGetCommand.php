<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:sysvar:get` — read a value from the ConfigBox system-vars store.
 *
 * The system-vars store (#__configbox_system_vars) is low-level internal bookkeeping (update version,
 * failed-update flag, last cleanup time...). For admin-configurable settings use `configbox:config:*`.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class SysvarGetCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:sysvar:get');
        $this->addArgument('key', InputArgument::REQUIRED, 'The system-var key to read.');
        $this->setDescription('Read a value from the ConfigBox system-vars store');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command prints the value of a ConfigBox system variable (raw, on stdout,
so it can be captured in a script). Prints nothing and exits 1 if the key does not exist.

  <info>bin/magento %command.name% latest_update_version</info>

System-vars are internal bookkeeping. For admin settings use <info>configbox:config:get</info>.

Exit codes:
  <info>0</info>  the value is printed
  <info>1</info>  there is no such system variable, or a mistyped option or a missing argument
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

        $key   = (string)$input->getArgument('key');
        $value = \ConfigboxCliHelper::getSystemVar($key);

        if ($value === null) {
            (new SymfonyStyle($input, $output))->error('No system-var "' . $key . '".');

            return Command::FAILURE;
        }

        // Raw value on stdout so it is scriptable (no chrome).
        $output->writeln($value, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
