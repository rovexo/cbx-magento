<?php
namespace Rovexo\Cbx\Model\Checkout;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\ComponentBoot;
use Rovexo\Cbx\Model\Prepare;

/**
 * window.checkoutConfig.cbxGuestAccountHint: what stands under the checkout's e-mail field for a guest with a
 * ConfigBox product in the cart ('' otherwise). Their order makes an account (Model\SilentAccount), so Magento's
 * "You can create an account after checkout." would be wrong. The same for every address: it must not tell who has an
 * account. Shown by view/frontend/web/js/checkout-email-mixin.js; the text is COMMERCE2_GUEST_EMAIL_HINT_ORDER.
 */
class GuestAccountConfigProvider implements ConfigProviderInterface
{
    /** @var CheckoutSession */
    protected $checkoutSession;
    /** @var CustomerSession */
    protected $customerSession;
    /** @var Prepare */
    protected $prepare;
    /** @var ComponentBoot */
    protected $boot;
    /** @var LoggerInterface */
    protected $logger;

    public function __construct(
        CheckoutSession $checkoutSession,
        CustomerSession $customerSession,
        Prepare $prepare,
        ComponentBoot $boot,
        LoggerInterface $logger
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->customerSession = $customerSession;
        $this->prepare = $prepare;
        $this->boot = $boot;
        $this->logger = $logger;
    }

    /**
     * @return array
     */
    public function getConfig()
    {
        return ['cbxGuestAccountHint' => $this->getHint()];
    }

    protected function getHint(): string
    {
        try {
            if ($this->customerSession->isLoggedIn()) {
                return '';
            }
            foreach ($this->checkoutSession->getQuote()->getAllVisibleItems() as $item) {
                if ((int) $this->prepare->getCbProductId($item->getProductId()) > 0) {
                    return $this->boot->ensure('a text of the checkout')
                        ? (string) \KText::_('COMMERCE2_GUEST_EMAIL_HINT_ORDER', 'We send your order confirmation and the access to your customer account here.')
                        : '';
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: no hint for the e-mail field of the checkout: ' . $e->getMessage());
        }

        return '';
    }
}
