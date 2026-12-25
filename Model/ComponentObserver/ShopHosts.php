<?php
namespace Rovexo\Cbx\Model\ComponentObserver;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A ConfigBox observer (KenedoObserver) the module registers itself (Observer\InitKenedo): names the addresses of all
 * the shop's store views for the dashboard's check of the website under Store Information (event
 * onConfigboxGetShopHosts, ConfigboxSetupChecks::checkStoreWebsite()).
 *
 * ConfigBox takes the shop's address from the store of the request (KenedoPlatformMagento2::getUrlBase()), which in
 * the admin is Magento's default base URL. A Magento installation may run a website or a store view on a domain of
 * its own: Store Information naming that domain is no sign of a move, so its host counts as the shop's own too.
 *
 * TO CHANGE IT: name a subclass of your own in your module's di.xml (Observer\InitKenedo's argument
 * componentObservers, item `shopHosts`) and return other addresses from getStoreBaseUrls(), or add hosts in an
 * observer of the customization folder, which runs before this one.
 */
class ShopHosts
{
    /**
     * @param string[] $hosts The addresses the shop runs on (hosts or URLs)
     * @return void
     */
    public function onConfigboxGetShopHosts(&$hosts)
    {
        try {
            foreach ($this->getStoreBaseUrls() as $url) {
                $hosts[] = $url;
            }
        } catch (\Throwable $e) {
            \KLog::log('Could not read the base URLs of Magento\'s store views: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * @return string[] The base URLs, plain and secure, of every store view
     */
    protected function getStoreBaseUrls()
    {
        $urls = [];
        $stores = ObjectManager::getInstance()->get(StoreManagerInterface::class)->getStores(false);

        foreach ($stores as $store) {
            foreach ([false, true] as $secure) {
                $url = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, $secure);
                if ($url !== '') {
                    $urls[] = $url;
                }
            }
        }

        return array_values(array_unique($urls));
    }
}
