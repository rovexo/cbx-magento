<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * One declared `configbox:custom:<name>` command, built from a customization-layer definition.
 *
 * The site's commands.php is read while Magento builds its command list, so each custom command
 * becomes a first-class console command: it appears in `bin/magento list`, carries its own
 * `--help` from the definition's longdesc, and is tab-completable. That is the whole benefit of
 * declaring over dispatching.
 *
 * The definition's callback is NOT called here beyond execute() — building this object costs a
 * closure, nothing more. Kenedo is booted only when the command actually runs.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class DeclaredCustomCommand extends AbstractConfigboxCommand
{
    /** @var string The custom command's name, as keyed in commands.php. */
    private $customName;

    /** @var array The validated definition (shortdesc, synopsis, longdesc, callback). */
    private $definition;

    /**
     * @param string $customName The custom command's name.
     * @param array  $definition The validated definition.
     */
    public function __construct(string $customName, array $definition)
    {
        $this->customName = $customName;
        $this->definition = $definition;

        parent::__construct();
    }

    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:custom:' . $this->customName);
        $this->addArgument('args', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Arguments passed through to the custom command.');
        $this->setDescription($this->definition['shortdesc'] !== '' ? $this->definition['shortdesc'] : 'A custom command from this site\'s customization layer');

        $help = $this->definition['longdesc'];

        if ($this->definition['synopsis'] !== '') {
            $usage = 'bin/magento configbox:custom:' . $this->customName . ' ' . $this->definition['synopsis'];
            $help = $help === '' ? $usage : $usage . "\n\n" . $help;
        }

        // The exit codes are the wrapper's, not the definition's: whatever the site writes, a cron job
        // or deploy script reads the same contract as on every stock command.
        $exitCodes = "Exit codes:\n"
            . "  <info>0</info>  the command succeeded\n"
            . "  <info>1</info>  it stopped with an error, or a missing argument\n"
            . "  <info>other</info>  any other code is the command's own";

        $this->setHelp($help === '' ? $exitCodes : $help . "\n\n" . $exitCodes);

        // The callback owns its option vocabulary; it cannot be declared here.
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

        [$args, $options] = CustomCommand::splitRawTokens((string)$this->getName());

        // One custom command's crash stays contained to that command.
        try {
            $exitCode = \ConfigboxCliHelper::executeCustomCliCommand($this->definition, $args, $options);
        } catch (\Throwable $e) {
            $io->error('Custom command "' . $this->customName . '" failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        return $exitCode === 0 ? Command::SUCCESS : $exitCode;
    }
}
