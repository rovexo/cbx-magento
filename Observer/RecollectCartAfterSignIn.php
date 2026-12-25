<?php
namespace Rovexo\Cbx\Observer;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * controller_action_predispatch: the first request after a sign-in recollects a cart with ConfigBox lines, once, so Magento's
 * mini cart and every other view of it carry the customer's prices (CartDueAfterSignIn).
 */
class RecollectCartAfterSignIn implements ObserverInterface
{
    /** @var CustomerSession */
    protected $customerSession;

    /** @var RecollectCartWithConfigboxLines */
    protected $recollect;

    public function __construct(CustomerSession $customerSession, RecollectCartWithConfigboxLines $recollect)
    {
        $this->customerSession = $customerSession;
        $this->recollect = $recollect;
    }

    public function execute(Observer $observer)
    {
        if (!$this->customerSession->getData(CartDueAfterSignIn::FLAG)) {
            return;
        }
        $this->customerSession->unsetData(CartDueAfterSignIn::FLAG);
        if ($this->customerSession->isLoggedIn()) {
            $this->recollect->execute($observer);
        }
    }
}
