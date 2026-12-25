<?php
namespace Rovexo\Cbx\Observer;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * customer_login: the cart is due for a recollect on the next request.
 *
 * Magento merges a guest's cart into the customer's while the sign-in is still under way, before ConfigBox's session acts as
 * the customer; its ConfigBox lines are then priced for the guest (journeys B08, B13). The request after the sign-in begins
 * with ConfigBox following the customer (InitKenedo), and RecollectCartAfterSignIn collects the cart there - not here, in the
 * middle of a sign-in that may be ConfigBox's own (a silent account).
 */
class CartDueAfterSignIn implements ObserverInterface
{
    const FLAG = 'cbx_cart_due';

    /** @var CustomerSession */
    protected $customerSession;

    public function __construct(CustomerSession $customerSession)
    {
        $this->customerSession = $customerSession;
    }

    public function execute(Observer $observer)
    {
        $this->customerSession->setData(self::FLAG, true);
    }
}
