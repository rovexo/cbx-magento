<?php
namespace Rovexo\Cbx\Plugin\Checkout;

use Magento\Checkout\Controller\Index\Index as CheckoutPage;
use Magento\Customer\Model\Session as CustomerSession;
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

    /** @var CustomerSession */
    private $customerSession;

    /** @var RedirectFactory */
    private $redirectFactory;

    public function __construct(
        OrderBlocker $orderBlocker,
        CustomerSession $customerSession,
        RedirectFactory $redirectFactory
    ) {
        $this->orderBlocker = $orderBlocker;
        $this->customerSession = $customerSession;
        $this->redirectFactory = $redirectFactory;
    }

    /**
     * @return string '' or the sentence for the signed-in customer
     */
    private function reason(): string
    {
        return $this->customerSession->isLoggedIn() ? $this->orderBlocker->reasonFor($this->customerSession->getCustomerId()) : '';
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
