<?php
/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 *
 * @copyright   Copyright Rovexo
 * @license     https://www.configbox.at/en/license
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:engine:status` — which engine this install runs.
 *
 * Thin wrapper over ConfigboxCliHelper::getEngineStatus(): the vocabulary set, the sources
 * version the component is built against (helpers/ENGINE_VERSION), the plaintext directory actually
 * served or the encoded bundle, and what the committed bundles were encoded from.
 *
 * @since  3.8.28
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class EngineStatusCommand extends AbstractConfigboxCommand
{

    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:engine:status');
        $this->setDescription('Show which engine this install runs: set, pinned sources version, served directory, bundle origin');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command says where the ConfigBox engine (rules, calculations,
configurator, addon) comes from on this install:

  - the vocabulary SET this checkout selects (protected_files, protected_files_cb4 or
    protected_files_cb4_objects), decided from helpers/cache.php and the classes present
  - the sources VERSION the component is built against (helpers/ENGINE_VERSION)
  - the plaintext directory actually served - or "encoded bundle" on an install without the sources
  - what the committed helpers/encoded/ bundles were encoded from (helpers/encoded/ENCODED_FROM)
  - the verdict: whether the bundles hold that set at that version

  <info>bin/magento %command.name%</info>

A dev site and a shipped install run the same engine only when the served directory and the bundle
origin name the same set at the same version. Exit code 1 when the bundles do not: an install without
the plaintext sources runs them and misreads what the engine returns, and no dev site can see that
(dev sites run the sources) - re-encode with build/encode-engine.sh before shipping. When this command
refuses to boot with "has no <version> directory", the protected-files checkout on this machine is
behind the component: pull it.

Exit codes:
  <info>0</info>  the bundles hold the engine this component is built for (or there is no record to compare)
  <info>1</info>  the bundles do not match - re-encode before shipping; or the status could not be read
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
        $io = new SymfonyStyle($input, $output);
        $io->title('CBX — Engine');

        $this->bootKenedo();

        try {
            $status = \ConfigboxCliHelper::getEngineStatus();
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return 1;
        }

        foreach (\ConfigboxCliHelper::describeEngineStatus($status) as $line) {
            $io->writeln($line);
        }

        $io->newLine();

        // A mismatch is a shipped install running an engine its component misreads - a deploy gate
        // worth failing on, like migrate --status. Unknown (no record) is not: it only says nothing.
        return ($status['bundlesMatch'] === false) ? 1 : 0;
    }
}
