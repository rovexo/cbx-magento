<?php
namespace Rovexo\Cbx\Plugin\Multishipping;

use Magento\Framework\Exception\LocalizedException;
use Magento\Multishipping\Model\Checkout\Type\Multishipping;
use Rovexo\Cbx\Model\OrderBlocker;

/**
 * The stop of Model\OrderBlocker for "Check Out with Multiple Addresses". That checkout makes its orders
 * itself and never calls QuoteManagement::submit(), so Plugin\Quote\OrderBlockerSubmit does not see them.
 */
class OrderBlockerCreateOrders
{
    /** @var OrderBlocker */
    private $orderBlocker;

    public function __construct(OrderBlocker $orderBlocker)
    {
        $this->orderBlocker = $orderBlocker;
    }

    /**
     * @param Multishipping $subject
     * @return null
     * @throws LocalizedException The customer may not order from the cart
     */
    public function beforeCreateOrders(Multishipping $subject)
    {
        $reason = $this->orderBlocker->reasonForCart($subject->getQuote());

        if ($reason !== '') {
            throw new LocalizedException(__($reason));
        }

        return null;
    }
}
