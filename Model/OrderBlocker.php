<?php
namespace Rovexo\Cbx\Model;

use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\Punchout\CartRegistry;

/**
 * Why a Magento customer may not order from the cart - ConfigBox's answer, for Magento's checkout.
 *
 * A sales partner whose quote prices are "Released by staff" (pricing mode on_request) orders nothing
 * straight from the cart, not even for itself: it requests a quote, and once the store released its
 * prices it accepts the quote as its order. That is ConfigboxCommerce2Partner::getPricingOrderBlocker(),
 * the rule ConfigBox's own checkout and cart exit apply (controllers/commerce2checkout.php placeOrder()).
 * On Magento the cart and checkout are Magento's, so the module asks the same question there:
 * QuoteManagement::submit() (Plugin\Quote\OrderBlockerSubmit - storefront, REST and GraphQL), the
 * multiple-addresses checkout (Plugin\Multishipping\OrderBlockerCreateOrders), the cart's checkout buttons
 * and the checkout page. Orders staff make in the admin are exempt.
 *
 * An accepted quote that becomes a Magento order (Model\HostOrder\AgentOrderPlacer) is exactly the way
 * such a partner orders, so it is let through ($placingAcceptedQuote).
 *
 * Never fatal: when ConfigBox cannot answer, the order goes through and it is logged - a broken ConfigBox
 * must not stop the store's checkout.
 */
class OrderBlocker
{
    /** @var bool Set by AgentOrderPlacer while it submits the cart of an accepted quote */
    public static $placingAcceptedQuote = false;

    /** @var array<int,string> Memo per customer id for this request */
    private $reasons = [];

    /** @var LoggerInterface */
    private $logger;

    /** @var ComponentBoot */
    private $boot;

    /** @var CartRegistry */
    private $punchoutCarts;

    /** @var BuyingOptions */
    private $buyingOptions;

    /** @var Prepare */
    private $prepare;

    public function __construct(
        LoggerInterface $logger,
        ComponentBoot $boot,
        CartRegistry $punchoutCarts,
        BuyingOptions $buyingOptions,
        Prepare $prepare
    ) {
        $this->logger = $logger;
        $this->boot = $boot;
        $this->punchoutCarts = $punchoutCarts;
        $this->buyingOptions = $buyingOptions;
        $this->prepare = $prepare;
    }

    /**
     * Whether this cart may be ordered in the shop: reasonFor() its customer, and a PunchOut session's cart
     * never - it goes back to the purchasing system, which sends the order.
     *
     * @param \Magento\Quote\Model\Quote|null $cart
     * @return string '' or the sentence to show
     */
    public function reasonForCart($cart): string
    {
        if (!$cart) {
            return '';
        }

        if ($this->punchoutCarts->isPunchoutCart((int) $cart->getId())) {
            $sentence = 'This cart goes back to your purchasing system, and the order is placed from there. Use "Transfer cart to purchasing system" in the cart.';
            return $this->boot->ensure('a translation') ? (string) \KText::_('PUNCHOUT_NO_CHECKOUT', $sentence) : $sentence;
        }

        return $this->reasonForShopCart($cart);
    }

    /**
     * reasonForCart() without the PunchOut case, for the cart page and the checkout page: a PunchOut cart
     * has its own way out there (Plugin\Checkout\PunchoutCartExit).
     *
     * @param \Magento\Quote\Model\Quote|null $cart
     * @return string '' or the sentence to show
     */
    public function reasonForShopCart($cart): string
    {
        if (!$cart) {
            return '';
        }

        $reason = $this->reasonFor($cart->getCustomerId());

        if ($reason === '') {
            $reason = $this->reasonForConfiguredItems($cart);
        }

        return $reason !== '' ? $reason : $this->reasonForOrderLimit($cart);
    }

    /**
     * A company buyer's order limit (ConfigboxCommerce2Mandate: per order and per month, set by the company's admin).
     * ConfigBox's own checkout turns an order above it into a quote a colleague approves; Magento's checkout has no
     * such way, so the order is refused with the reason, and the buyer asks for a quote in the product page's window
     * instead, which the colleague approves.
     *
     * The cart's amount is Magento's subtotal after discounts, net and in the base currency - prices are entered net.
     * The month's sum counts ConfigBox's orders only: Magento's own orders are not in it.
     *
     * @param \Magento\Quote\Model\Quote $cart
     * @return string '' or the sentence to show
     */
    protected function reasonForOrderLimit($cart): string
    {
        $customerId = (int) $cart->getCustomerId();

        if ($customerId <= 0 || self::$placingAcceptedQuote || !$this->boot->ensure('the order limit, order let through')) {
            return '';
        }

        try {
            $partyId = (int) \ConfigboxCommerce2Party::getPartyIdByPlatformUserId($customerId);
            if ($partyId <= 0 || !class_exists('ConfigboxCommerce2Mandate')) {
                return '';
            }
            $net = $cart->getBaseSubtotalWithDiscount();
            if ($net === null) {
                $net = $cart->getBaseSubtotal();
            }
            $excess = \ConfigboxCommerce2Mandate::getExcess($partyId, (float) $net);
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: could not check the order limit of customer ' . $customerId . ', order let through: ' . $e->getMessage());
            return '';
        }

        if (!$excess) {
            return '';
        }

        $lead = (string) \KText::_('COMMERCE2_MANDATE_HOST_ORDER_REFUSED', 'This order is above your order limit and needs a colleague\'s approval: please ask for a quote instead.');

        return trim($lead . ' ' . (string) $excess['text']);
    }

    /**
     * @param \Magento\Quote\Model\Quote $cart
     * @return string The first ConfigBox product's reason its customer may not order it, '' for none
     */
    protected function reasonForConfiguredItems($cart): string
    {
        if (self::$placingAcceptedQuote) {
            return '';
        }

        foreach ($cart->getAllVisibleItems() as $item) {
            $cbProductId = (int) $this->prepare->getCbProductId($item->getProductId());
            if ($cbProductId <= 0) {
                continue;
            }
            $buying = $this->buyingOptions->forProduct($cbProductId, (int) $cart->getCustomerId());
            if (!$buying->mayOrder) {
                return (string) $buying->orderBlocker;
            }
        }

        return '';
    }

    /**
     * @param int|null $customerId Magento customer id; a guest (0 / null) is never blocked here
     * @return string '' when the customer may order from the cart, else the sentence to show
     */
    public function reasonFor($customerId): string
    {
        $customerId = (int) $customerId;

        if ($customerId <= 0 || self::$placingAcceptedQuote) {
            return '';
        }

        if (isset($this->reasons[$customerId])) {
            return $this->reasons[$customerId];
        }

        if (!$this->boot->ensure('the order check, order let through')) {
            return '';
        }

        try {
            $partyId = (int) \ConfigboxCommerce2Party::getPartyIdByPlatformUserId($customerId);
            $reason = $partyId ? (string) \ConfigboxCommerce2Partner::getPricingOrderBlocker($partyId) : '';
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: could not tell whether customer ' . $customerId . ' may order, order let through: ' . $e->getMessage());
            $reason = '';
        }

        return $this->reasons[$customerId] = $reason;
    }
}
