<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Class InitKenedo
 *
 * Boots the ConfigBox library on every controller dispatch (frontend and admin), and on the
 * storefront binds ConfigBox's own session to the signed-in Magento customer.
 *
 * THE BINDING IS DONE HERE, PER REQUEST, AND NOT ON MAGENTO'S LOGIN/LOGOUT EVENTS. ConfigBox keeps
 * its customers in its own session cookie, independent of Magento's; what links a ConfigBox user to
 * a Magento customer is the row's platform_user_id, and until this call nothing on Magento ever set
 * it - a signed-in customer configured as an anonymous temporary ConfigBox user. Asking the
 * platform "who is signed in?" at the start of every request and making the session act as that
 * customer (or detaching it after a logout) covers every way the answer can change: the login
 * form, a persistent "remember me" session restored at request start, an admin's "login as
 * customer", a logout in another tab. A login observer would see only the first of those - and
 * customer_logout fires BEFORE Magento clears the session, so an observer there would still see a
 * signed-in customer. One place, every request, nothing to keep in step.
 *
 * Never fatal: the sync failing must not take the page down with it, so it is logged and the
 * request goes on as whatever the session already was.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 * @see      \ConfigboxUserHelper::syncWithPlatformUser()
 */
class InitKenedo implements ObserverInterface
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
        $kenedo = new KenedoLoader();
        $kenedo->initKenedo();

        // Magento's page cache follows ConfigBox's customer groups and settings (Model\ComponentObserver\PageCache)
        \KenedoObserver::registerObserver(\Rovexo\Cbx\Model\ComponentObserver\PageCache::class);

        try {
            \ConfigboxUserHelper::syncWithPlatformUser();
        } catch (\Throwable $e) {
            \KLog::log('Binding the ConfigBox session to the Magento customer failed: ' . $e->getMessage(), 'error');
        }
    }
}
