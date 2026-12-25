<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:sysvar:set` — write a value to the ConfigBox system-vars store.
 *
 * For support and recovery, not routine configuration — a wrong value here changes how ConfigBox behaves
 * on the next init. For admin-configurable settings use `configbox:config:set`.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class SysvarSetCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:sysvar:set');
        $this->addArgument('key', InputArgument::REQUIRED, 'The system-var key to write.');
        $this->addArgument('value', InputArgument::REQUIRED, 'The value to store (stored as a string).');
        $this->setDescription('Write a value to the ConfigBox system-vars store');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command sets a ConfigBox system variable.

  <info>bin/magento %command.name% last_cleanup ""</info>

<comment>Caution:</comment> system-vars are internal bookkeeping. A wrong value (e.g. a bogus
latest_update_version) can change how ConfigBox behaves on the next init. This is meant for support and
recovery, not routine configuration — use <info>configbox:config:set</info> for admin settings.

For the migration-related vars, prefer the purpose-built commands over raw writes:
<info>configbox:migrate:unblock</info> clears <comment>failed_update_detected</comment> (and the recorded
failure details, with an explanation first), and its <info>--skip-version</info> moves
<comment>latest_update_version</comment> safely (format-checked, confirmed).

Exit codes:
  <info>0</info>  the value is stored
  <info>1</info>  it could not be stored, or a mistyped option or a missing argument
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

        $key   = (string)$input->getArgument('key');
        $value = (string)$input->getArgument('value');

        try {
            \ConfigboxCliHelper::setSystemVar($key, $value);
        } catch (\Throwable $e) {
            $io->error('Could not set system-var "' . $key . '": ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success('Set system-var "' . $key . '" = "' . $value . '".');

        return Command::SUCCESS;
    }
}
