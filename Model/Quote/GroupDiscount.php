<?php
namespace Rovexo\Cbx\Model\Quote;

use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;
use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\Tax\Model\Config as TaxConfig;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\BuyRequest\ConfigurationApplier;
use Rovexo\Cbx\Model\ComponentBoot;

/**
 * The ConfigBox customer group's discount in Magento's cart.
 *
 * ConfigBox gives a customer group up to five discount tiers ("from 1000 net: 10 %"). ConfigBox's own cart
 * applies them (ConfigboxModelCart::getCartDetails()); on Magento the cart is Magento's, so this does it
 * there - with the same rule for the tier (ConfigboxCustomerGroupHelper::getDiscount()) and the same
 * rounding (ConfigboxDiscountSplit).
 *
 * It is written as a DISCOUNT OF THE ITEMS, the way a cart price rule is. Everything after that is
 * Magento's own: the "Discount (...)" line in cart, checkout, order, invoice, credit memo and e-mails, and
 * tax on what is left (as the shop's tax settings say).
 *
 * - From the cart on. Product page and configurator show the price without it.
 * - Only products configured with ConfigBox get it, and only they count towards the tier - with their whole
 *   price, Magento's product price included. A plain Magento product is none of ConfigBox's business.
 * - It comes after the shop's cart price rules, on what they leave.
 * - The group is that of the customer the cart belongs to, whoever works on it (an order made in the admin,
 *   a REST client).
 * - A cart made from a ConfigBox quote carries the quote's discount instead (QUOTE_DISCOUNT).
 *
 * Never fatal: when ConfigBox cannot answer, the cart has no group discount and it is logged.
 */
class GroupDiscount extends AbstractTotal
{
    /** Data key of a Magento quote: this net discount (base currency) instead of the customer group's */
    const QUOTE_DISCOUNT = 'configbox_quote_discount';

    /** Data key of a cart item: its share of the group's discount, net, base currency. Set by collectTotals() */
    const ITEM_DISCOUNT = 'configbox_group_discount';

    /** Key of our entry in the address's discount descriptions */
    const DESCRIPTION_KEY = 'configbox_group_discount';

    /** Magento's total code of discounts (Magento\SalesRule\Model\Quote\Discount) */
    const DISCOUNT = 'discount';

    /** @var ComponentBoot */
    private $boot;

    /** @var PriceCurrencyInterface */
    private $priceCurrency;

    /** @var TaxConfig */
    private $taxConfig;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        ComponentBoot $boot,
        PriceCurrencyInterface $priceCurrency,
        TaxConfig $taxConfig,
        LoggerInterface $logger
    ) {
        $this->boot = $boot;
        $this->priceCurrency = $priceCurrency;
        $this->taxConfig = $taxConfig;
        $this->logger = $logger;
        $this->setCode('configbox_group_discount');
    }

    /**
     * @param Quote                       $quote
     * @param ShippingAssignmentInterface $shippingAssignment
     * @param Total                       $total
     * @return $this
     */
    public function collect(Quote $quote, ShippingAssignmentInterface $shippingAssignment, Total $total)
    {
        parent::collect($quote, $shippingAssignment, $total);

        $address = $shippingAssignment->getShipping()->getAddress();
        $isFromQuote = $quote->hasData(self::QUOTE_DISCOUNT);

        // The items of this address; a discount is worked out for the whole cart and shared out, so an
        // amount is given once, not once per address (checkout with multiple addresses).
        $here = [];
        foreach ($shippingAssignment->getItems() as $item) {
            $here[spl_object_id($item)] = true;
        }

        $items = [];
        $nets = [];
        $remaining = [];

        if ($here) {
            foreach ($quote->getAllAddresses() as $quoteAddress) {
                foreach ($quoteAddress->getAllItems() as $item) {
                    $key = spl_object_id($item);
                    if (isset($items[$key]) || $item->getParentItem() || !$this->isConfigured($item) || (!$isFromQuote && $item->getNoDiscount())) {
                        continue;
                    }
                    $items[$key] = $item;
                    $item->unsetData(self::ITEM_DISCOUNT);
                    $nets[$key] = $this->netOf($item);
                    $remaining[$key] = max(0.0, $nets[$key] - $this->netDiscountOf($item));
                }
            }
        }

        $shares = [];
        $label = '';

        if ($items && $this->boot->ensure('the customer group discount, cart left without it')) {
            try {
                if ($isFromQuote) {
                    $shares = $this->split((float) $quote->getData(self::QUOTE_DISCOUNT), $items, $remaining);
                } else {
                    $discount = \ConfigboxCustomerGroupHelper::getDiscount($this->groupOf($quote), array_sum($nets));
                    $shares = $this->split($this->amountOf($discount, $remaining), $items, $remaining);
                    $label = $this->labelOf($discount);
                }
            } catch (\Throwable $e) {
                $this->logger->error('ConfigBox: no customer group discount on cart ' . $quote->getId() . ': ' . $e->getMessage());
                $shares = [];
            }
        }

        $given = 0.0;

        foreach ($shares as $key => $net) {
            if ($net > 0.0 && isset($here[$key])) {
                $given += $net;
                $this->discountItem($items[$key], $net, $nets[$key], $total);
            }
        }

        $this->describe($address, $total, $given > 0.0 ? $label : '');

        if ($given > 0.0) {
            $total->setSubtotalWithDiscount($total->getSubtotal() + $total->getDiscountAmount());
            $total->setBaseSubtotalWithDiscount($total->getBaseSubtotal() + $total->getBaseDiscountAmount());
            $address->setDiscountAmount($total->getDiscountAmount());
            $address->setBaseDiscountAmount($total->getBaseDiscountAmount());
            $address->setSubtotalWithDiscount($total->getSubtotalWithDiscount());
            $address->setBaseSubtotalWithDiscount($total->getBaseSubtotalWithDiscount());
        }

        return $this;
    }

    /**
     * Nothing of its own to show: the amount is in Magento's discount line.
     *
     * @param Quote $quote
     * @param Total $total
     * @return array
     */
    public function fetch(Quote $quote, Total $total)
    {
        return [];
    }

    /**
     * @param AbstractItem $item
     * @return bool Whether it was configured with ConfigBox
     */
    private function isConfigured($item): bool
    {
        $product = $item->getProduct();
        $optionIds = $product ? $product->getCustomOption('option_ids') : null;

        if (!$optionIds) {
            return false;
        }

        foreach (explode(',', (string) $optionIds->getValue()) as $optionId) {
            $option = $product->getOptionById($optionId);
            if ($option && $option->getType() === ConfigurationApplier::OPTION_TYPE) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line's net in base currency. An item of another address may not have its row total yet.
     *
     * @param AbstractItem $item
     * @return float
     */
    private function netOf($item): float
    {
        $net = (float) $item->getBaseRowTotal();

        return $net ?: (float) $item->getBaseCalculationPrice() * (float) $item->getQty();
    }

    /**
     * What the shop's cart price rules took off the line already, net.
     *
     * @param AbstractItem $item
     * @return float
     */
    private function netDiscountOf($item): float
    {
        return (float) $item->getBaseDiscountAmount() / $this->grossFactor($item);
    }

    /**
     * What to multiply a net discount with to get the one to write. Where prices are entered with tax,
     * Magento's tax calculation takes the item's discount off the price with tax and works the net out from
     * there; where they are entered without, it takes it off the net. ("Apply Discount On Prices" only says
     * what the shop's own rules take their percentage of - the calculation does not look at it.)
     *
     * @param AbstractItem $item
     * @return float
     */
    private function grossFactor($item): float
    {
        $net = (float) $item->getBaseRowTotal();

        if (!$net || !$this->taxConfig->priceIncludesTax($item->getStore())) {
            return 1.0;
        }

        return ((float) $item->getBaseRowTotalInclTax() / $net) ?: 1.0;
    }

    /**
     * @param Quote $quote
     * @return object Group data of the cart's customer
     */
    private function groupOf(Quote $quote)
    {
        $customerId = (int) $quote->getCustomerId();
        $userId = $customerId ? (int) \ConfigboxUserHelper::getUserIdByPlatformUserId($customerId) : 0;

        $groupId = $userId
            ? (int) \ConfigboxUserHelper::getGroupId($userId)
            : (int) \ConfigboxCommerce2Company::getStoreDefaultGroupId();

        return \ConfigboxUserHelper::getGroupData($groupId);
    }

    /**
     * @param object  $discount  ConfigboxCustomerGroupHelper::getDiscount() - its figures are negative
     * @param float[] $remaining The lines' net after the shop's own discounts
     * @return float Positive amount, net, base currency
     */
    private function amountOf($discount, array $remaining): float
    {
        if (empty($discount->level)) {
            return 0.0;
        }

        $amount = ($discount->type === 'amount')
            ? -(float) $discount->amount
            : -array_sum($remaining) * (float) $discount->percentage / 100;

        return max(0.0, $amount);
    }

    /**
     * Shares an amount out over the lines like ConfigBox's cart: by tax rate, then by line.
     *
     * @param float          $amount
     * @param AbstractItem[] $items
     * @param float[]        $remaining
     * @return float[] item key => net share
     */
    private function split(float $amount, array $items, array $remaining): array
    {
        $amount = min($amount, array_sum($remaining));

        if ($amount <= 0.0) {
            return [];
        }

        $netByRate = [];
        $byRate = [];

        foreach ($items as $key => $item) {
            $rate = \ConfigboxDiscountSplit::rateKey($item->getTaxPercent());
            $netByRate[$rate] = ($netByRate[$rate] ?? 0.0) + $remaining[$key];
            $byRate[$rate][$key] = $remaining[$key];
        }

        $shares = [];

        foreach (\ConfigboxDiscountSplit::allocate($amount, $netByRate) as $rate => $share) {
            $shares += \ConfigboxDiscountSplit::allocate($share, $byRate[$rate]);
        }

        return $shares;
    }

    /**
     * @param AbstractItem $item
     * @param float        $net    Its share of the discount, net, base currency
     * @param float        $rowNet
     * @param Total        $total
     */
    private function discountItem($item, float $net, float $rowNet, Total $total)
    {
        $base = $this->priceCurrency->round($net * $this->grossFactor($item));
        $rate = (float) $item->getBaseRowTotal() ? (float) $item->getRowTotal() / (float) $item->getBaseRowTotal() : 1.0;
        $amount = $this->priceCurrency->round($base * $rate);

        if (!(float) $item->getBaseDiscountAmount() && $rowNet) {
            $item->setDiscountPercent(round($net / $rowNet * 100, 2));
        }

        $item->setBaseDiscountAmount((float) $item->getBaseDiscountAmount() + $base);
        $item->setDiscountAmount((float) $item->getDiscountAmount() + $amount);

        $item->setData(self::ITEM_DISCOUNT, $net);

        $total->addBaseTotalAmount(self::DISCOUNT, -$base);
        $total->addTotalAmount(self::DISCOUNT, -$amount);
    }

    /**
     * What ConfigBox's cart says: the tier's label and its percentage, "Trade discount 10%".
     *
     * @param object $discount
     * @return string
     */
    private function labelOf($discount): string
    {
        $parts = [trim((string) $discount->title)];

        if ($discount->type === 'percentage') {
            $parts[] = cbtaxrate(abs((float) $discount->percentage));
        }

        return trim(implode(' ', array_filter($parts, 'strlen')));
    }

    /**
     * Adds the label to the discount line's description. The address's array is what Magento builds the
     * description from again when it gets to the shipping discount; it lives as long as the address.
     *
     * @param \Magento\Quote\Model\Quote\Address $address
     * @param Total                              $total
     * @param string                             $label
     */
    private function describe($address, Total $total, string $label)
    {
        $descriptions = $address->getDiscountDescriptionArray();
        $descriptions = is_array($descriptions) ? $descriptions : [];

        if ($label === '' && !isset($descriptions[self::DESCRIPTION_KEY])) {
            return;
        }

        unset($descriptions[self::DESCRIPTION_KEY]);

        if ($label !== '') {
            $descriptions[self::DESCRIPTION_KEY] = $label;
        }

        $address->setDiscountDescriptionArray($descriptions);
        $address->setDiscountDescription(implode(', ', array_unique($descriptions)));
        $total->setDiscountDescription($address->getDiscountDescription());
    }
}
