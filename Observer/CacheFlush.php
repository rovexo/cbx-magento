<?php

namespace Rovexo\Cbx\Observer;

use Magento\Framework\App\Area;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Class CacheFlush
 *
 * Clears the ConfigBox caches whenever the Magento cache is flushed or cleaned, so admins need
 * no separate `configbox:cache:clear` step. Wired to `adminhtml_cache_flush_all` (Flush Cache
 * Storage / `bin/magento cache:flush`) and `adminhtml_cache_flush_system` (Flush Magento Cache /
 * `bin/magento cache:clean`) — both fire from the admin UI AND from the CLI commands.
 *
 * The CLI case works despite APCu being per-process: purgeCache() bumps ConfigBox's shared
 * cache-generation file, which renames the APCu key namespace for every process, so the web
 * workers' entries are orphaned and rebuild lazily.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CacheFlush implements ObserverInterface
{
    /**
     * Implementation of execute() method
     *
     * @param Observer $observer Observer object
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        // A broken ConfigBox install must never make `bin/magento cache:flush` fail - that
        // command is deploy/recovery tooling. Log and move on instead.
        try {
            // On Magento, observers/System.php already leaves migrations to `setup:upgrade` and
            // `configbox:migrate`. The constant keeps it that way if that ever changes: a cache flush must
            // not mutate the database (same reasoning as in Console\AbstractConfigboxCommand::bootKenedo()).
            if (!defined('CB_SUPPRESS_AUTO_UPDATES')) {
                define('CB_SUPPRESS_AUTO_UPDATES', true);
            }

            // From the CLI cache commands no area code is set yet (getAreaCode() throws until one
            // is); from the admin UI it already is. Same guarded pattern as bootKenedo().
            $state = ObjectManager::getInstance()->get(State::class);
            try {
                $state->getAreaCode();
            } catch (\Magento\Framework\Exception\LocalizedException $e) {
                $state->setAreaCode(Area::AREA_FRONTEND);
            }

            $kenedo = new KenedoLoader();
            $kenedo->initKenedo();
            \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();

            \ConfigboxCacheHelper::purgeCache();
        } catch (\Throwable $e) {
            // KLog may not be loaded if the boot itself failed - fall back to PHP's error log.
            if (class_exists('KLog', false)) {
                \KLog::log('Clearing the ConfigBox cache during a Magento cache flush failed: '
                    . $e->getMessage(), 'error');
            } else {
                error_log('ConfigBox: cache clear during Magento cache flush failed: ' . $e->getMessage());
            }
        }
    }
}
