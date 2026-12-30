<?php

namespace Rovexo\Cbx\Console;

use Magento\Framework\App\Area;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Base class for the ConfigBox bin/magento console commands.
 *
 * ConfigBox runs on its own multi-platform "Kenedo" framework, not stock Magento MVC. The real work of
 * every CLI command lives in the platform-agnostic core class ConfigboxCliHelper (helpers/cli.php in
 * the shared library), which is shared by the Joomla, WordPress and Magento CLI wrappers. These Magento
 * command classes are thin: they parse Symfony console input, make sure Kenedo is booted (bootKenedo()
 * below), call one ConfigboxCliHelper method, and print the result.
 *
 * This mirrors the Joomla console commands (administrator/components/com_configbox/src/Console/*) one
 * for one — same commands, same arguments, same core methods — so behaviour is identical across hosts.
 *
 * Registration: etc/di.xml adds each command to Magento\Framework\Console\CommandListInterface. Magento
 * instantiates every registered command on every bin/magento call, so constructors stay default and all
 * bootstrapping happens inside execute() via bootKenedo().
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 * @see      \ConfigboxCliHelper The reusable core (helpers/cli.php in the shared library).
 */
abstract class AbstractConfigboxCommand extends Command
{
    /**
     * Whether Kenedo has been initialised in this process yet.
     *
     * @var bool
     */
    private static $kenedoBooted = false;

    /**
     * Boots the Kenedo framework (and thereby ConfigBox) inside the bin/magento process.
     *
     * Kenedo detects the host via class_exists('\Magento\Framework\App\Bootstrap'); under bin/magento
     * that class is autoloadable and the ObjectManager is up, so the 'magento2' platform and its
     * DB/session/user wiring resolve as in a web request. The one thing bin/magento does NOT provide is
     * an area code — Magento's State::getAreaCode() throws until one is set, and the platform adapter's
     * isAdminArea()/isSiteArea() (and any front-end rendering run-task triggers) call it. We set
     * 'frontend' so ConfigBox front-end code paths behave as they would in a web request.
     *
     * initKenedo() guards itself against double-initialisation, so calling this from more than one
     * command in the same process (or twice) is safe.
     *
     * @param bool $applyUpdates Pass false from the migrate* commands, see below.
     *
     * @return void
     */
    protected function bootKenedo(bool $applyUpdates = true): void
    {
        if (self::$kenedoBooted) {
            return;
        }

        // ConfigBox applies outstanding migrations as a side effect of booting (observers/System.php).
        // That is what every web request wants, but it is wrong for the migration commands themselves:
        // `configbox:migrate --status` would apply the migrations it was asked to only report on, and a
        // failing script would surface as a raw bootstrap stack trace rather than the command's own
        // diagnostics. Those commands pass false and drive applyUpdates() explicitly.
        if (!$applyUpdates && !defined('CB_SUPPRESS_AUTO_UPDATES')) {
            define('CB_SUPPRESS_AUTO_UPDATES', true);
        }

        self::prepareMagento();

        // This process is a console and passes the back office's permission gates: said here, by the entry point,
        // before the component starts.
        $runtime = dirname((string) (new \ReflectionClass(KenedoLoader::class))->getFileName()) . '/src/Framework/Runtime.php';
        if (is_file($runtime)) {
            require_once $runtime;
            \Rovexo\CbxCore\Framework\Runtime::declare(true, true);
        }

        $kenedo = new KenedoLoader();
        $kenedo->initKenedo();
        \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();

        self::$kenedoBooted = true;

        // A command that only makes sense with an add-on follows it (ConfigboxCliHelper::COMMAND_ADDONS):
        // without the add-on in the licence it refuses with one line on stderr and exit code 2.
        if (method_exists('\ConfigboxCliHelper', 'getAddonRefusal')) {
            $refusal = \ConfigboxCliHelper::getAddonRefusal((string) $this->getName());

            if ($refusal !== null) {
                fwrite(STDERR, $refusal . PHP_EOL);
                exit(\ConfigboxCliHelper::EXIT_ADDON_REQUIRED);
            }
        }

        // The key this command runs with: the one in CBX_KEY, else the server key. From here on the command acts
        // as that key; without the permission it needs, it refuses with one line on stderr and exit code 3.
        if (method_exists('\ConfigboxCliHelper', 'getKeyRefusal')) {
            $refusal = \ConfigboxCliHelper::getKeyRefusal((string) $this->getName());

            if ($refusal !== null) {
                fwrite(STDERR, $refusal . PHP_EOL);
                exit(\ConfigboxCliHelper::EXIT_KEY_REFUSED);
            }
        }
    }

    /**
     * What Magento needs before CBX starts in a console: an area (setup:upgrade and bin/magento set none) and the site's
     * name, which the licence check reads and which no request gives here. Also the start of the component's own
     * commands (CommandList::getComponentCommands()).
     */
    public static function prepareMagento(): void
    {
        // ObjectManager::getInstance() (not constructor DI): Magento instantiates every registered
        // command on each bin/magento call, so command constructors must stay free of dependencies.
        $state = ObjectManager::getInstance()->get(State::class);

        try {
            $state->getAreaCode();
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            // No area set yet (getAreaCode() throws until one is) - the normal bin/magento case.
            $state->setAreaCode(Area::AREA_FRONTEND);
        }

        // The engine's licence check asks which site this is, and without a request nothing says so: the
        // store's own address does, the same name a visitor's request carries.
        if (empty($_SERVER['SERVER_NAME'])) {
            $baseUrl = (string) ObjectManager::getInstance()->get(StoreManagerInterface::class)->getStore()->getBaseUrl();
            $host = (string) parse_url($baseUrl, PHP_URL_HOST);
            if ($host !== '') {
                $_SERVER['SERVER_NAME'] = $host;
            }
        }
    }

    /**
     * Prints the ['level' => ..., 'text' => ...] lines the ConfigboxCliHelper describe*() methods
     * return. Keeping the wording in the platform-agnostic core (and only the rendering here) is why
     * the Joomla, WordPress and Magento CLIs say the same thing.
     *
     * @param SymfonyStyle $io    The output style.
     * @param array        $lines Lines as returned by a ConfigboxCliHelper describe*() method.
     *
     * @return void
     */
    protected function renderLines(SymfonyStyle $io, array $lines): void
    {
        foreach ($lines as $line) {
            switch ($line['level']) {
                case 'success':
                    $io->success($line['text']);
                    break;

                case 'warning':
                    $io->warning($line['text']);
                    break;

                case 'error':
                    $io->error($line['text']);
                    break;

                case 'note':
                    $io->note($line['text']);
                    break;

                default:
                    $io->text($line['text']);
                    break;
            }
        }
    }
}
