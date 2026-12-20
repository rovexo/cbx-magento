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
 * Saving a company (its customer group, its pricing) needs nothing: the people it concerns get a new key.
 */
class PageCache
{
    /** Models whose records decide what a customer group may do */
    const MODELS = ['customergroups', 'config'];

    /**
     * @param string $modelName KenedoModel::getModelName(), e.g. 'customergroups'
     * @param mixed  $data
     */
    public function onAfterStoreRecord($modelName, $data)
    {
        if (!in_array((string) $modelName, self::MODELS, true)) {
            return;
        }

        try {
            ObjectManager::getInstance()->get(TypeListInterface::class)->cleanType('full_page');
        } catch (\Throwable $e) {
            \KLog::log('Could not clean Magento\'s page cache after saving ConfigBox ' . $modelName . ': ' . $e->getMessage(), 'warning');
        }
    }
}
