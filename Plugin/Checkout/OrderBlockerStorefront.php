<?php
namespace Rovexo\Cbx\Plugin\Checkout;

use Magento\Checkout\Controller\Index\Index as CheckoutPage;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Controller\Result\RedirectFactory;
use Rovexo\Cbx\Model\OrderBlocker;

/**
 * The storefront side of Model\OrderBlocker, for a customer who may not order from the cart:
 *
 * - the cart page's "Proceed to Checkout" (Magento\Checkout\Block\Onepage\Link) and "Check Out with
 *   Multiple Addresses" (Magento\Multishipping\Block\Checkout\Link) give way to the component's
 *   sentence, which says what to do instead (request a quote);
 * - the checkout page (checkout/index/index - the mini cart's button leads there) sends the customer
 *   back to the cart, where the sentence stands.
 *
 * The cart page is not full-page cached, so the per-customer answer is safe there. The real stop is
 * Plugin\Quote\OrderBlockerSubmit.
 */
class OrderBlockerStorefront
{
    /** @var OrderBlocker */
    private $orderBlocker;

    /** @var CheckoutSession */
    private $checkoutSession;

    /** @var RedirectFactory */
    private $redirectFactory;

    public function __construct(
        OrderBlocker $orderBlocker,
        CheckoutSession $checkoutSession,
        RedirectFactory $redirectFactory
    ) {
        $this->orderBlocker = $orderBlocker;
        $this->checkoutSession = $checkoutSession;
        $this->redirectFactory = $redirectFactory;
    }

    /** @var string|null Memo for this request: both links of the cart page ask */
    private $reason = null;

    /**
     * @return string '' or the sentence for this visitor's cart: their own reason, or one of a ConfigBox
     *                product in it (guests too - they count as ConfigBox's default customer group)
     */
    private function reason(): string
    {
        if ($this->reason === null) {
            $this->reason = $this->orderBlocker->reasonForShopCart($this->checkoutSession->getQuote());
        }

        return $this->reason;
    }

    /**
     * The checkout buttons on the cart page.
     *
     * @param \Magento\Framework\View\Element\AbstractBlock $subject
     * @param string $html
     * @return string
     */
    public function afterToHtml($subject, $html)
    {
        $reason = $this->reason();

        if ($reason === '') {
            return $html;
        }

        // Only the one-page link carries the sentence, so it shows once when both links are there.
        if (!($subject instanceof \Magento\Checkout\Block\Onepage\Link)) {
            return '';
        }

        return '<div class="message notice cb-order-blocker"><div>' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '</div></div>';
    }

    /**
     * The checkout page.
     *
     * @param CheckoutPage $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundExecute(CheckoutPage $subject, callable $proceed)
    {
        if ($this->reason() === '') {
            return $proceed();
        }

        return $this->redirectFactory->create()->setPath('checkout/cart');
    }
}
