<?php

namespace Rovexo\Cbx\Console;

use Magento\Framework\Console\CommandList as MagentoCommandList;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Magento's command list, plus this site's declared ConfigBox custom commands.
 *
 * WHY A PREFERENCE AND NOT A PLUGIN. `bin/magento` assembles its command list before Magento's
 * interception is active — a plugin on CommandListInterface is simply never called (verified: an
 * afterGetCommands() that writes a marker file produces no marker). What IS honoured at that point
 * is plain DI resolution: Cli::getApplicationCommands() calls
 * `objectManager->create(CommandListInterface::class)`, so a `preference` is picked up normally.
 *
 * The cost of a preference is that it is last-one-wins across modules. If another extension also
 * prefers its own CommandListInterface, one of the two loses. That is the ecosystem risk this
 * approach carries and the reason the `configbox:custom` dispatcher remains: it is registered as an
 * ordinary di.xml command and keeps working whatever happens to this preference.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CommandList extends MagentoCommandList
{
    /**
     * Returns Magento's commands plus one per custom command this site declares.
     *
     * @return \Symfony\Component\Console\Command\Command[]
     */
    public function getCommands()
    {
        $commands = parent::getCommands();

        try {
            // ConfigBox applies outstanding migrations as a side effect of booting, and this boot
            // happens while the command LIST is assembled — before any command's execute(). Without
            // this constant, `bin/magento list` would migrate the database and
            // `configbox:migrate --status` could never suppress what already happened.
            if (!defined('CB_SUPPRESS_AUTO_UPDATES')) {
                define('CB_SUPPRESS_AUTO_UPDATES', true);
            }

            if (!class_exists('ConfigboxCliHelper', false)) {
                $kenedo = new KenedoLoader();
                $kenedo->initKenedo();
                \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            }

            foreach (\ConfigboxCliHelper::loadCustomCliCommands() as $name => $definition) {
                $commands[] = new DeclaredCustomCommand($name, $definition);
            }
            $commands = array_merge($commands, $this->getComponentCommands());
        } catch (\Throwable $e) {
            // Silent on purpose: this runs while the console is being built, before any output
            // object exists, and a warning here would corrupt machine-readable output such as
            // `list --format=json`. `configbox:custom` reports the load failure in full.
            return $commands;
        }

        return $commands;
    }

    /**
     * The component's own commands that Magento takes as they are, through the component's adapter for Symfony consoles
     * (the same command as on the other platforms, not one written again here). A store's module can add a name with a
     * plugin or a preference on this class.
     *
     * @return string[]
     */
    protected function getComponentCommandNames()
    {
        return ['configbox:platform:check'];
    }

    /**
     * @return \Symfony\Component\Console\Command\Command[]
     */
    protected function getComponentCommands()
    {
        $names = $this->getComponentCommandNames();
        $adapter = new \Rovexo\CbxCore\Framework\Console\Symfony\SymfonyCommands(
            \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Framework\Platform\Paths::class)->getDirCustomization(),
            static function () {
                AbstractConfigboxCommand::prepareMagento();
                (new KenedoLoader())->initKenedo();
                \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            },
            new \Rovexo\CbxCore\Framework\Console\CommandLine('php bin/magento', [PHP_BINARY, BP . '/bin/magento'], BP)
        );

        $commands = [];
        foreach ($adapter->getAll() as $command) {
            if (in_array($command->getName(), $names, true)) {
                $commands[] = $command;
            }
        }

        return $commands;
    }
}
