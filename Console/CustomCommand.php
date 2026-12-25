<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:custom` — dispatcher for the customization layer's own CLI commands.
 *
 * Thin Magento wrapper over the shared core (ConfigboxCliHelper::loadCustomCliCommands() /
 * executeCustomCliCommand()). Mirrors the WordPress dispatcher (ConfigboxCliCommand::custom()).
 *
 * THE DESIGN DECISION — dispatch lazily, never register. The integrator's commands file is loaded
 * when this command RUNS, never at registration time, and always inside a catch(Throwable). If it
 * were loaded while building the command list it would execute on every `bin/magento` invocation,
 * and a parse error there would take down `configbox:migrate` — precisely the recovery tooling you
 * need when a site is broken. The cost is that custom commands do not appear in `bin/magento list`;
 * `bin/magento configbox:custom` with no argument is the discovery surface instead.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CustomCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:custom');
        $this->addArgument('command_name', InputArgument::OPTIONAL, 'The custom command to run. Omit to list what this site has installed.');
        $this->addArgument('args', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Positional arguments passed through to the custom command.');
        $this->setDescription('Run a site-specific CLI command from the ConfigBox customization layer');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command runs commands this SITE defines, not ones ConfigBox ships. They
live in one file in the upgrade-safe customization layer:

  <comment>app/code/Rovexo/CbxCustomizations/view/customizations/cli/commands.php</comment>

which returns an array of definitions (name => callback/shortdesc/synopsis). See
<comment>docs/customization/com_configbox_custom_cli_commands.md</comment> for the contract.

  <info>bin/magento %command.name%</info>                        list what is installed
  <info>bin/magento %command.name% order-export 30 --format=csv</info>

Options are passed through to the callback untouched, so a custom command may define any it likes;
they are not declared here and Magento does not validate them.

A broken commands file breaks ONLY this command — the stock suite, including
<comment>configbox:migrate</comment>, keeps working. Exit codes are passed through for cron and deploy scripts.

Exit codes:
  <info>0</info>  the custom command succeeded, or the list is printed
  <info>1</info>  the commands file could not be loaded, there is no such custom command, or it stopped with an
     error
  <info>other</info>  any other code is the custom command's own
HELP
        );

        // The callback owns its own option vocabulary, so this command cannot declare it up front.
        // Unknown options must reach the callback rather than being refused by the console.
        $this->ignoreValidationErrors();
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

        // Lazy load behind a catch: a broken customization file must only break THIS namespace.
        try {
            $commands = \ConfigboxCliHelper::loadCustomCliCommands();
        } catch (\Throwable $e) {
            $io->error('The custom CLI commands file could not be loaded (' . \ConfigboxCliHelper::getCustomCliCommandsPath() . '): ' . $e->getMessage());

            return Command::FAILURE;
        }

        [$args, $options] = self::splitRawTokens((string) $this->getName());
        $name = array_shift($args);

        if ($name === null) {
            return $this->listCommands($io, $commands);
        }

        if (!isset($commands[$name])) {
            $available = count($commands) ? implode(', ', array_keys($commands)) : '(none installed)';
            $io->error('No custom command "' . $name . '". Available: ' . $available . '.');

            return Command::FAILURE;
        }

        // One custom command's crash stays contained to that command.
        try {
            $exitCode = \ConfigboxCliHelper::executeCustomCliCommand($commands[$name], $args, $options);
        } catch (\Throwable $e) {
            $io->error('Custom command "' . $name . '" failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        return $exitCode === 0 ? Command::SUCCESS : $exitCode;
    }

    /**
     * Lists the custom commands installed on this site.
     *
     * @param SymfonyStyle $io       The output style.
     * @param array        $commands The loaded command definitions.
     *
     * @return int The command exit code.
     */
    private function listCommands(SymfonyStyle $io, array $commands): int
    {
        if (count($commands) === 0) {
            $io->note('No custom CLI commands are installed - there is no ' . \ConfigboxCliHelper::getCustomCliCommandsPath() . '.');
            $io->writeln('A developer can add site-specific commands there; see docs/customization/com_configbox_custom_cli_commands.md.');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($commands as $commandName => $def) {
            $rows[] = [trim('bin/magento configbox:custom ' . $commandName . ' ' . $def['synopsis']), $def['shortdesc']];
        }

        $io->table(['Command', 'Description'], $rows);

        return Command::SUCCESS;
    }

    /**
     * Splits this invocation's raw argv tail into positional arguments and options.
     *
     * Read from argv rather than from InputInterface on purpose: the callback defines its own
     * options, so they are undeclared here, and Symfony's parsed input cannot report an option it
     * was never told about. `--` is honoured as the end-of-options marker; everything after it is
     * positional even if it starts with a dash.
     *
     * Shared with DeclaredCustomCommand, which needs exactly the same parsing.
     *
     * @param string $commandName The console name this invocation used, i.e. the argv token the
     *                            custom command's own tokens follow.
     *
     * @return array{0: array<int, string>, 1: array<string, string|bool>} [args, options]
     */
    public static function splitRawTokens(string $commandName): array
    {
        $argv = isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? $_SERVER['argv'] : [];
        $position = array_search($commandName, $argv, true);
        $tokens = $position === false ? [] : array_slice($argv, $position + 1);

        $args = [];
        $options = [];
        $endOfOptions = false;

        foreach ($tokens as $token) {

            if (!$endOfOptions && $token === '--') {
                $endOfOptions = true;
                continue;
            }

            if (!$endOfOptions && strpos($token, '--') === 0) {
                $body = substr($token, 2);
                $equals = strpos($body, '=');

                if ($equals === false) {
                    $options[$body] = true;
                } else {
                    $options[substr($body, 0, $equals)] = substr($body, $equals + 1);
                }

                continue;
            }

            $args[] = $token;

        }

        return [$args, $options];
    }
}
