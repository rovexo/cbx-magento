<?php
namespace Rovexo\Cbx\Plugin\Quote;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Rovexo\Cbx\Model\OrderBlocker;

/**
 * The server-side stop for a customer who may not order from the cart (Model\OrderBlocker). It sits on
 * QuoteManagement::submit(), where the checkout's place order, REST (carts/mine/payment-information,
 * carts/mine/order) and GraphQL placeOrder end - so hiding a button is never the only thing in the way.
 * Registered in etc/di.xml (all areas), switched off in etc/adminhtml/di.xml: staff ordering for the
 * customer decide for the store. The multiple-addresses checkout does not come through here and has its
 * own stop (Plugin\Multishipping\OrderBlockerCreateOrders).
 */
class OrderBlockerSubmit
{
    /** @var OrderBlocker */
    private $orderBlocker;

    public function __construct(OrderBlocker $orderBlocker)
    {
        $this->orderBlocker = $orderBlocker;
    }

    /**
     * @param QuoteManagement $subject
     * @param Quote $quote
     * @param array $orderData
     * @return null
     * @throws LocalizedException The customer may not order from the cart
     */
    public function beforeSubmit(QuoteManagement $subject, $quote, $orderData = [])
    {
        $reason = $this->orderBlocker->reasonForCart($quote);

        if ($reason !== '') {
            throw new LocalizedException(__($reason));
        }

        return null;
    }
}
