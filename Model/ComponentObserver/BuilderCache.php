<?php
namespace Rovexo\Cbx\Model\ComponentObserver;

use Magento\Framework\App\ObjectManager;
use Rovexo\Cbx\Model\Builder\Presence;

/**
 * A ConfigBox observer (KenedoObserver, registered in Observer\InitKenedo): when the product builder opens or closes,
 * the X-Magento-Vary cookie follows at once. builder::open ends with KenedoPlatform::redirect(), which on Magento never
 * reaches Magento's response, so Observer\BuilderContext alone would set it one request late - and that request would
 * be a visitor's page from the cache.
 */
class BuilderCache
{
    /**
     * @param int $userId
     * @param int $productId
     */
    public function onAfterOpenBuilder($userId = 0, $productId = 0)
    {
        ObjectManager::getInstance()->get(Presence::class)->sendContextNow();
    }

    public function onAfterCloseBuilder()
    {
        ObjectManager::getInstance()->get(Presence::class)->sendContextNow();
    }
}
