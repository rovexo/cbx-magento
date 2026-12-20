<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Rovexo\Cbx\Model\SilentAccount;

/**
 * A customer finished the checkout - on the storefront, over REST or GraphQL; never an order staff make in the
 * admin: a guest with a ConfigBox product gets an account (Model\SilentAccount).
 */
class GuestOrderAccount implements ObserverInterface
{
    /** @var SilentAccount */
    protected $silentAccount;

    public function __construct(SilentAccount $silentAccount)
    {
        $this->silentAccount = $silentAccount;
    }

    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getData('order');

        if ($order instanceof Order) {
            $this->silentAccount->forOrder($order);
        }
    }
}
