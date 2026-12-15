<?php
namespace Rovexo\Cbx\Plugin\Checkout;

use Magento\Checkout\Controller\Index\Index as CheckoutPage;
use Magento\Framework\Controller\Result\RedirectFactory;

/**
 * The way out of Magento's cart for somebody who came from a purchasing system (PunchOut): the cart is
 * not checked out here, it goes back to that system. Replaces the cart page's checkout buttons with
 * "Transfer cart to purchasing system" (the counterpart of views/cart/tmpl/punchoutbuttons.php), and
 * sends the checkout page - the mini cart's button leads there - back to the cart.
 *
 * The cart page is not full-page cached, so the per-session answer is safe there.
 */
class PunchoutCartExit
{
    /** @var RedirectFactory */
    private $redirectFactory;

    /** @var bool|null */
    private $inPunchout = null;

    public function __construct(RedirectFactory $redirectFactory)
    {
        $this->redirectFactory = $redirectFactory;
    }

    /**
     * Never fatal: when ConfigBox cannot answer, Magento's cart and checkout stay as they are.
     *
     * @return bool
     */
    private function inPunchout(): bool
    {
        if ($this->inPunchout === null) {
            try {
                $this->inPunchout = \ConfigboxPunchoutHelper::isAvailable() && \ConfigboxPunchoutHelper::getActiveSession() !== null;
            } catch (\Throwable $e) {
                $this->inPunchout = false;
                \KLog::log('Could not read the PunchOut session: ' . $e->getMessage(), 'error');
            }
        }

        return $this->inPunchout;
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
        if (!$this->inPunchout()) {
            return $html;
        }

        // The one-page link carries the button, so it shows once when both links are there.
        if (!($subject instanceof \Magento\Checkout\Block\Onepage\Link)) {
            return '';
        }

        // In the store view the buyer is in; the router takes the path with or without the store code.
        $url = rtrim(\KenedoPlatform::p()->getStorefrontHomeUrl(), '/') . '/cbx-api/punchout/returnCart';

        return '<p class="punchout-cart-note">'
            . hsc(\KText::_('PUNCHOUT_CART_NOTE', 'You came here from your purchasing system. When the cart is as you want it, transfer it - the order is then placed from there.'))
            . '</p>'
            . '<a rel="nofollow" class="action primary checkout button-punchout-return" href="' . hsc($url) . '"><span>'
            . hsc(\KText::_('PUNCHOUT_CART_RETURN', 'Transfer cart to purchasing system'))
            . '</span></a>';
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
        return $this->inPunchout() ? $this->redirectFactory->create()->setPath('checkout/cart') : $proceed();
    }
}
