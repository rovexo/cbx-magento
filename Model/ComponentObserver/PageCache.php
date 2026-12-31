<?php
namespace Rovexo\Cbx\Model\ComponentObserver;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\ObjectManager;

/**
 * A ConfigBox observer (KenedoObserver) the module registers itself (Observer\InitKenedo): cleans Magento's
 * full-page cache when ConfigBox's customer groups or settings are saved.
 *
 * Magento caches its product pages per visitor kind (Observer\BuyingOptionsContext, PricesOnRequestContext):
 * what a customer group may do - order, ask for a quote, see prices - is part of the page. A visitor keeps the
 * cache key of their last visit, so after a group's switches change they would get the old buttons from the
 * cache until it expires. Such changes are rare; a clean page cache is the safe answer.
 *
 * The cleaning also raises RIGHTS_VERSION, which Observer\BuyingOptionsContext puts into the vary value: a member of
 * the changed group may still bring the vary cookie of their last visit, and no page is made or found under the old
 * value, so every visitor gets the buttons of their group as it is now (H02).
 *
 * Saving a company (its customer group, its pricing) needs nothing: the people it concerns get a new key.
 *
 * A CHANGED COMMERCE SETTING (onCbxCommerceSettingChanged, CBX 4.2.1) renews the pages too: the mode (off, trial,
 * live) and most of Commerce's settings decide which buttons a product page has, and they are no model record, so
 * onAfterStoreRecord never told of them - a mode changed on the command line or in the back office showed only after
 * the next cache clean. The list of settings that change a page is not kept here: a store's own fields are settings
 * too. Left out are only the names written while a request is served (self::REQUEST_SCOPED_PREFIX, such as a payment
 * provider's __test_mode) and the bookkeeping names in self::BOOKKEEPING. The pages are renewed once per request,
 * however many settings one save changes.
 */
class PageCache
{
    /** Models whose records decide what a customer group may do */
    const MODELS = ['customergroups', 'config'];

    /** The system variable (cbx_system_vars) Observer\BuyingOptionsContext reads */
    const RIGHTS_VERSION = 'page_cache_rights_version';

    /** Commerce settings with this beginning are written while a request is served and change no page */
    const REQUEST_SCOPED_PREFIX = '__';

    /** Commerce settings that record what happened and change no page: when the store went live */
    const BOOKKEEPING = ['switched_at'];

    /** @var bool Whether this request renewed the pages already */
    protected static $renewed = false;

    /**
     * @param string $modelName KenedoModel::getModelName(), e.g. 'customergroups'
     * @param mixed  $data
     */
    public function onAfterStoreRecord($modelName, $data)
    {
        if (!in_array((string) $modelName, self::MODELS, true)) {
            return;
        }

        $this->renew((string) $modelName);
    }

    /**
     * @param string      $key      The Commerce setting's name
     * @param string|null $previous Its value before, null where it was not there
     * @param string|null $value    Its value now
     */
    public function onCbxCommerceSettingChanged($key, $previous = null, $value = null)
    {
        $key = (string) $key;

        if (strpos($key, self::REQUEST_SCOPED_PREFIX) === 0 || in_array($key, self::BOOKKEEPING, true) || self::$renewed) {
            return;
        }

        self::$renewed = true;
        $this->renew('Commerce setting ' . $key);
    }

    /**
     * Raises the rights version and cleans Magento's page cache.
     *
     * @param string $what What changed, for the log
     */
    protected function renew($what)
    {
        try {
            \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Framework\Data\SystemVariables::class)->set(self::RIGHTS_VERSION, (string) time());
        } catch (\Throwable $e) {
            \KLog::log('Could not raise the page cache\'s rights version after a change of ConfigBox ' . $what . ': ' . $e->getMessage(), 'warning');
        }

        try {
            ObjectManager::getInstance()->get(TypeListInterface::class)->cleanType('full_page');
        } catch (\Throwable $e) {
            \KLog::log('Could not clean Magento\'s page cache after a change of ConfigBox ' . $what . ': ' . $e->getMessage(), 'warning');
        }
    }
}
