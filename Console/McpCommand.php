<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `configbox:mcp` — expose ConfigBox to an AI assistant over the Model Context Protocol.
 *
 * Thin bin/magento wrapper over the platform-agnostic core, ConfigboxMcpHelper
 * (components/com_configbox/helpers/mcp.php). All protocol handling, the tool registry and the schema
 * generator live there and are shared with the WordPress and Magento wrappers; this class only
 * (1) boots Kenedo, and (2) supplies the one thing the core cannot know — the argv needed to re-invoke
 * *this* host's CLI for a child process.
 *
 * TWO MODES
 * ---------
 *   configbox:mcp           the server. Speaks newline-delimited JSON-RPC 2.0 on stdin/stdout and
 *                           runs until the client closes stdin. This is what an MCP client launches.
 *   configbox:mcp --call    internal worker. Reads ONE {"name":...,"arguments":{...}} JSON object
 *                           from stdin, runs that tool, writes one JSON line, exits. The server mode
 *                           spawns this for every tools/call.
 *
 * WHY A CHILD PROCESS PER CALL
 * ----------------------------
 * Correctness, not performance. Models are process-wide singletons that memoise their query results
 * per call signature, so a long-running server would answer every repeated read from the first one's
 * rows and never see a record changed in between — quietly wrong answers rather than a visible
 * failure. Four controllers also end the request outright by design (adminorderslip, invoice,
 * quotation, ipn — a file download or a PSP webhook body IS the whole response), so a future tool
 * reaching one would take a long-running dispatcher down with it; and a fatal in one call would kill
 * the whole server. A fresh process is the cheapest reliable isolation the framework offers.
 *
 * --in-process bypasses all of that and is meant for debugging only.
 *
 * Registering with an MCP client (example, Claude Code). It has to run under the SITE's PHP, so on a
 * containerised dev site wrap it the way you would any other configbox:* command. It needs a key of its own in CBX_KEY:
 *   claude mcp add cbx -- ddev exec CBX_KEY=cbx_12_xxx php docroot/bin/magento configbox:mcp --read-only
 *
 * @since  3.4.4
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12; the key in CBX_KEY 2026-12-27).
class McpCommand extends AbstractConfigboxCommand
{

    /**
     * Seconds to wait for a child worker before giving up on a tool call.
     *
     * @var  integer
     */
    private const CALL_TIMEOUT = 120;

    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:mcp');
        $this->addOption(
            'call',
            null,
            InputOption::VALUE_NONE,
            'Internal: run a single tool call read as JSON from stdin, print the JSON result, exit. '
                . 'Used by the server mode to isolate each call in its own process.'
        );
        $this->addOption(
            'in-process',
            null,
            InputOption::VALUE_NONE,
            'Run tool calls in this process instead of spawning a worker per call. Faster, but only '
                . 'safe while the tool set is read-only. Intended for debugging.'
        );
        $this->addOption(
            'read-only',
            null,
            InputOption::VALUE_NONE,
            'Withhold everything that changes something, so the assistant only reads. Recommended unless you '
                . 'specifically want it to work for you.'
        );
        $this->addOption(
            'scope',
            's',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Narrow what this server may do, as <area>:<level> - catalog:manage, orders:view. Repeat for several. '
                . 'It never does more than the key in CBX_KEY holds.'
        );
        $this->addOption(
            'preset',
            'p',
            InputOption::VALUE_REQUIRED,
            'A named scope set: author, fulfilment, erp, production, insights, improve, translate, operator, everything. '
                . 'Combines with --scope.'
        );

        $this->setDescription('Run the CBX MCP server on stdio for an AI assistant on this machine');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command runs a Model Context Protocol server on stdin/stdout, giving an
AI assistant structured access to the CBX catalog: products, configurator pages, questions,
answers and product lists.

It speaks newline-delimited JSON-RPC 2.0 and runs until the client closes stdin, which is how MCP
clients start and stop a stdio server. You would not normally run it by hand — you register it. It
must run under the SITE's PHP (the CBX core is ionCube-encoded and the database host is often
only resolvable from inside the application environment), so on a containerised dev site, wrap it:

  <info>claude mcp add cbx -e CBX_KEY=cbx_12_xxx -- php /path/to/site/bin/magento %command.name%</info>
  <info>claude mcp add cbx -- ddev exec CBX_KEY=cbx_12_xxx php docroot/bin/magento %command.name% --read-only</info>

<comment>IT NEEDS A KEY OF ITS OWN</comment> in the environment variable <info>CBX_KEY</info>: a personal key or a key of the store, made with
<info>cbx:key:create</info> or in the back office. The assistant may do what that key holds. The server key is refused.

Reading:
  <info>cbx_describe_entity</info>  fields, types, required flags and filters for an entity
  <info>cbx_list_entities</info>    list records, with filters and paging
  <info>cbx_get_entity</info>       read one record by id

Writing (omitted entirely with <info>--read-only</info>):
  <info>cbx_create_entity</info>    create a record
  <info>cbx_update_entity</info>    change one — send only the fields you want changed
  <info>cbx_delete_entity</info>    delete one by id

Running the store (each tool with its own permission):
  <info>cbx_describe_install</info>           versions, migrations, charset, languages (system:view)
  <info>cbx_describe_customization</info>     what this store has customized (catalog:view)
  <info>cbx_apply_migrations</info> …         one tool per admin operation, each with its own permission

This is a selection. The server offers more than thirty back-office tools (materials, orders,
conversations, product transfer among them); the client's tool list is the full, current set, and
the storefront tools a customer's assistant uses are served over <info>POST /cbx-api/mcp</info>, not here.

The tool schemas are GENERATED from each Kenedo model's getPropertyDefinitions(), so they track the
models rather than drifting from them. Translatable fields appear once per active language, keyed
<comment>field-en-GB</comment>, <comment>field-de-DE</comment>, … because that is what the models read.

Each tool call runs in its own short-lived child process (see the class docblock for why). Pass
<info>--in-process</info> to skip that while debugging.

What the assistant may do is what its key holds. <info>--scope</info>, <info>--preset</info> and <info>--read-only</info> narrow it further for this
server. <info>cbx:key:permissions</info> prints the permissions. The same key works over <info>POST /cbx-api/mcp</info>.

<comment>The tools that change something change the live store immediately - no staging, no undo.</comment> Use --read-only unless
you specifically want the assistant to work for you. An AI that can also run commands on this server is not held
back by its key.

Exit codes:
  <info>0</info>  the client closed the connection (the normal end)
  <info>1</info>  an unknown --scope or --preset, or a mistyped option or a missing argument
  <info>2</info>  AI agents, procurement and API is not part of the CBX licence (one stderr line addon_required: ai)
  <info>3</info>  no key in CBX_KEY, or one that does not work
HELP
        );
    }

    /**
     * Executes the command.
     *
     * @param   InputInterface   $input   The console input.
     * @param   OutputInterface  $output  The console output.
     *
     * @return  integer  The command exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Kenedo first: a scope resolves to a grant through ConfigboxMcpHelper, a component class.
        // Until 2026-09-07 this command never booted before resolving and worked only because the
        // console plugin had booted Kenedo as a side effect of registering the customization's
        // declared commands; a plugin change dropped that and every `configbox:mcp` died with
        // "Class ConfigboxMcpHelper not found". The worker boots without the migration pass (see
        // runWorker); bootKenedo() is idempotent, so the run*() calls below stay as they are.
        $this->bootKenedo(!$input->getOption('call'));

        $refusal = \ConfigboxCliHelper::getAssistantKeyRefusal();

        if ($refusal !== null) {
            fwrite(STDERR, $refusal . PHP_EOL);

            return \ConfigboxCliHelper::EXIT_KEY_REFUSED;
        }

        $scopes = $this->resolveScopes($input);

        // Worker mode: one tool call, then exit.
        if ($input->getOption('call')) {
            return $this->runWorker($output, $scopes);
        }

        return $this->runServer((bool) $input->getOption('in-process'), $scopes);
    }

    /**
     * Server mode: hand stdin/stdout to the protocol loop in the core.
     *
     * @param   boolean  $inProcess  Run tool calls here instead of spawning a worker each time.
     * @param   string[] $scopes    The scopes this server may use.
     *
     * @return  integer
     */
    private function runServer(bool $inProcess, array $scopes): int
    {
        $this->bootKenedo();

        // Applies to this process, which is what stops the withheld tools being ADVERTISED. The worker
        // gets told separately (buildWorkerCommand passes the scopes on), because that is the process
        // where the refusal actually has to hold.
        \ConfigboxMcpHelper::setGrantedScopes($scopes);

        $dispatcher = $inProcess
            ? \ConfigboxMcpHelper::dispatchInProcess()
            : $this->buildSubprocessDispatcher($scopes);

        return \ConfigboxMcpHelper::runStdioLoop($dispatcher);
    }

    /**
     * Worker mode: read one tool call from stdin, run it, print one JSON line.
     *
     * The envelope is deliberately tiny and separate from JSON-RPC — the parent, not the worker, owns
     * the protocol. A thrown tool error comes back as ok:false and the parent re-throws it, so it
     * surfaces to the model as an MCP tool error it can correct.
     *
     * @param   OutputInterface  $output    The console output.
     * @param   string[]         $scopes    The scopes this worker may use.
     *
     * @return  integer
     */
    private function runWorker(OutputInterface $output, array $scopes): int
    {
        $raw     = (string) file_get_contents('php://stdin');
        $request = json_decode($raw, true);

        if (!\is_array($request) || !isset($request['name'])) {
            $output->writeln(json_encode(['ok' => false, 'error' => 'Worker got no valid tool call on stdin.']), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }

        $arguments = (isset($request['arguments']) && \is_array($request['arguments'])) ? $request['arguments'] : [];

        // Boot WITHOUT the automatic migration pass. The server process already booted normally and
        // applied anything outstanding; making every worker re-check is pure per-call latency, and a
        // migration firing inside a short-lived worker is the last place we would want to discover it.
        $this->bootKenedo(false);

        // The refusal that matters. Not advertising a tool only hides it; a client can still ask for
        // it by name, and this is the process that would otherwise do the writing.
        \ConfigboxMcpHelper::setGrantedScopes($scopes);

        try {
            $result = \ConfigboxMcpHelper::executeTool((string) $request['name'], $arguments);
        } catch (\Throwable $e) {
            $output->writeln(json_encode(['ok' => false, 'error' => $e->getMessage()]), OutputInterface::OUTPUT_RAW);

            // A tool rejecting its arguments is a normal outcome, not a CLI failure.
            return Command::SUCCESS;
        }

        $output->writeln(
            json_encode(['ok' => true, 'result' => $result], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            OutputInterface::OUTPUT_RAW
        );

        return Command::SUCCESS;
    }

    /**
     * Builds the dispatcher that runs each tool call in a fresh `configbox:mcp --call` process.
     *
     * This is the piece the platform-agnostic core cannot provide: only the host wrapper knows how its
     * own CLI is invoked.
     *
     * @return  callable
     */
    private function buildSubprocessDispatcher(array $scopes): callable
    {
        $command = $this->buildWorkerCommand($scopes);

        return static function (string $name, array $arguments) use ($command) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open($command, $descriptors, $pipes, BP);

            if (!\is_resource($process)) {
                throw new \RuntimeException('Could not start the CBX MCP worker process.');
            }

            fwrite($pipes[0], json_encode(['name' => $name, 'arguments' => $arguments]));
            fclose($pipes[0]);

            [$stdout, $stderr, $timedOut] = self::readWithDeadline($process, $pipes);

            fclose($pipes[1]);
            fclose($pipes[2]);

            $exitCode = proc_close($process);

            if ($timedOut) {
                throw new \RuntimeException(
                    'The CBX MCP worker did not finish within ' . self::CALL_TIMEOUT . 's and was killed. '
                        . 'Output so far: ' . trim($stdout . ' ' . $stderr)
                );
            }

            // The worker prints exactly one JSON line, but a host that emits a deprecation notice or a
            // startup warning would prepend noise. Take the last non-empty line that parses.
            $decoded = null;

            foreach (array_reverse(array_filter(array_map('trim', explode("\n", $stdout)))) as $line) {
                $candidate = json_decode($line, true);

                if (\is_array($candidate) && \array_key_exists('ok', $candidate)) {
                    $decoded = $candidate;
                    break;
                }
            }

            if ($decoded === null) {
                throw new \RuntimeException(
                    'The CBX MCP worker returned no usable result (exit code ' . $exitCode . '). '
                        . 'Output was: ' . trim($stdout . ' ' . $stderr)
                );
            }

            if (empty($decoded['ok'])) {
                throw new \RuntimeException((string) ($decoded['error'] ?? 'Unknown worker error.'));
            }

            return (array) ($decoded['result'] ?? []);
        };
    }

    /**
     * Drains a worker's stdout and stderr concurrently, under a real deadline.
     *
     * Two reasons this is not just two stream_get_contents() calls:
     *
     *  - stream_set_timeout() does NOT apply to proc_open() pipes (it is a socket-stream facility), so
     *    the only way to actually bound a call is to poll and kill.
     *  - Draining stdout to EOF before touching stderr deadlocks if the worker ever fills the stderr
     *    buffer — one PHP deprecation dump is enough. Both pipes have to be read as they fill.
     *
     * @param   resource  $process  The proc_open() handle.
     * @param   array     $pipes    Its pipe array.
     *
     * @return  array{0: string, 1: string, 2: bool}  stdout, stderr, and whether we hit the deadline.
     */
    private static function readWithDeadline($process, array $pipes): array
    {
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buffers  = [1 => '', 2 => ''];
        $open     = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = microtime(true) + self::CALL_TIMEOUT;

        while ($open !== []) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                proc_terminate($process);

                return [$buffers[1], $buffers[2], true];
            }

            $read   = array_values($open);
            $write  = null;
            $except = null;

            $seconds = (int) $remaining;
            $micro   = (int) (($remaining - $seconds) * 1000000);

            if (@stream_select($read, $write, $except, $seconds, $micro) === false) {
                break;
            }

            foreach ($read as $stream) {
                $key   = ($stream === $pipes[1]) ? 1 : 2;
                $chunk = fread($stream, 8192);

                if ($chunk !== false && $chunk !== '') {
                    $buffers[$key] .= $chunk;
                    continue;
                }

                if (feof($stream)) {
                    unset($open[$key]);
                }
            }
        }

        return [$buffers[1], $buffers[2], false];
    }

    /**
     * The shell command that re-invokes this CLI in worker mode.
     *
     * Derived from the running process rather than hardcoded, so it keeps working whatever the site is
     * called and wherever it lives — a hardcoded path would be wrong on every install but this one.
     *
     * @return  string
     */
    private function buildWorkerCommand(array $scopes): string
    {
        $php = \PHP_BINARY !== '' ? \PHP_BINARY : 'php';

        // The console entry point that is currently running (normally <magento root>/bin/magento).
        $script = $_SERVER['SCRIPT_FILENAME'] ?? ($_SERVER['argv'][0] ?? '');

        if ($script === '' || !is_file($script)) {
            $script = BP . '/bin/magento';
        }

        // MUST be absolute. It is typically invoked as a path relative to the shell's cwd
        // ("php docroot/bin/magento ..."), and proc_open() runs the worker from BP — so a
        // relative path here resolves against the wrong directory and the worker cannot start.
        $absolute = realpath($script);

        if ($absolute !== false) {
            $script = $absolute;
        }

        $command = escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($this->getName()) . ' --call --no-interaction';

        // Carry the restriction into the worker - see runWorker(). Always passed explicitly rather
        // than letting the worker re-derive a default: the worker is the process that does the
        // writing, so its grant must be the one this server resolved, not one it guessed.
        foreach ($scopes as $scope) {
            $command .= ' --scope=' . escapeshellarg($scope);
        }

        return $command;
    }

    /**
     * The permissions this run may use: those of the key in CBX_KEY, narrowed by --scope, --preset or --read-only.
     *
     * @param   InputInterface  $input  The console input.
     *
     * @return  string[]
     */
    private function resolveScopes(InputInterface $input): array
    {
        $scopes = (array) $input->getOption('scope');
        $preset = $input->getOption('preset');

        if ($preset !== null && $preset !== '') {
            $scopes = array_merge(\ConfigboxApiTokenHelper::expandPreset((string) $preset), $scopes);
        }

        if ($scopes) {
            return \ConfigboxCliHelper::getAssistantGrant(\ConfigboxApiTokenHelper::normaliseScopes($scopes));
        }

        return \ConfigboxCliHelper::getAssistantGrant($input->getOption('read-only') ? \ConfigboxMcpHelper::getReadGrant() : []);
    }
}
