<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:run-task` — run a ConfigBox controller task from the CLI, exactly as the /cbx-api/ endpoint
 * would over HTTP.
 *
 * This is the CLI equivalent of requesting the cbx-api endpoint with
 *   controller=<controller>&task=<task>&<params...>
 * The <param> arguments play the role of GET/POST parameters. The command runs the task, captures the
 * component's output (no page chrome — output_mode defaults to view_only), and prints it.
 *
 * With --user you specify which user the task runs as: ConfigBox behaves as if that user is logged in
 * (the acting user is set on ConfigBox's own session, so carts/orders/config resolve to that user).
 *
 * Thin Magento wrapper over ConfigboxCliHelper::runTask() / ::resolveUserId().
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class RunTaskCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:run-task');
        $this->addArgument(
            'controller',
            InputArgument::REQUIRED,
            'ConfigBox controller name (e.g. cart, configuratorpage).'
        );
        $this->addArgument(
            'task',
            InputArgument::OPTIONAL,
            'Controller task to run (a public controller method).',
            'display'
        );
        $this->addArgument(
            'param',
            InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
            'Request parameters as key=value pairs (the GET/POST equivalents), space-separated.'
        );
        $this->addOption(
            'user',
            'u',
            InputOption::VALUE_REQUIRED,
            'Run as this user (ConfigBox behaves as if logged in). Accepts an e-mail, a ConfigBox user id, '
                . 'or platform:<host-user-id>. Omit to run as a guest.'
        );
        $this->addOption(
            'output-mode',
            null,
            InputOption::VALUE_REQUIRED,
            'Output mode: view_only (component output only, the default), in_html_doc, or in_platform_output.',
            'view_only'
        );

        $this->setDescription('Run a ConfigBox controller task from the CLI (like the cbx-api endpoint)');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command runs a ConfigBox controller task from the command line exactly as
the <comment>/cbx-api/</comment> endpoint runs it over HTTP. The task's output is captured and printed;
by default only the component's own output is produced (output_mode=view_only, no page chrome).

Positional arguments:
  <info>controller</info>  the Kenedo controller name (required)
  <info>task</info>        the task / public controller method (default: display)
  <info>param...</info>    any number of key=value request parameters (GET/POST equivalents)

Examples:

  # Run the "display" task of the cart controller as a guest
  <info>bin/magento %command.name% cart</info>

  # Run a specific task with parameters, as a particular user (by e-mail)
  <info>bin/magento %command.name% configuratorpage makeselection \
    questionId=112 selection=3 pageId=29 --user=customer@example.com</info>

  # Run as a ConfigBox user id, or as a mapped host (Magento) user id
  <info>bin/magento %command.name% cart display --user=42</info>
  <info>bin/magento %command.name% cart display --user=platform:815</info>

Because tasks that expect POST data read it from the request the same way, values you pass are visible to
the task via ConfigBox's KRequest regardless of GET/POST — there is no separate flag for method.

Exit codes:
  <info>0</info>  the task ran; its output is printed
  <info>1</info>  a parameter is not key=value, --user names nobody, or the task failed (also an unknown
     controller or task); or a mistyped option or a missing argument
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

        $controller = (string)$input->getArgument('controller');
        $task       = (string)$input->getArgument('task');
        $rawParams  = (array)$input->getArgument('param');
        $userArg    = $input->getOption('user');
        $outputMode = (string)$input->getOption('output-mode');

        // Boot first: ConfigboxCliHelper only becomes autoloadable once Kenedo is initialised.
        $this->bootKenedo();

        // Parse key=value params into an associative array (shared, console-agnostic glue).
        try {
            $params = \ConfigboxCliHelper::parseKeyValueParams($rawParams);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        // Resolve the acting user, if one was requested.
        $cbUserId = null;

        if ($userArg !== null && $userArg !== '') {
            try {
                $cbUserId = \ConfigboxCliHelper::resolveUserId($userArg);
            } catch (\Throwable $e) {
                $io->error('Could not resolve --user: ' . $e->getMessage());

                return Command::FAILURE;
            }
        }

        // Run the task and capture its output.
        try {
            $result = \ConfigboxCliHelper::runTask($controller, $task, $params, $cbUserId, $outputMode);
        } catch (\Throwable $e) {
            $io->error('Task failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        // Print the raw task output verbatim on stdout (this is the "response body"). Use writeln with
        // OUTPUT_RAW so console styling/escaping does not mangle HTML/JSON.
        $output->writeln($result, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
