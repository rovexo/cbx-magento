<?php

namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use Rovexo\Cbx\Model\BuyRequest\ConfigurationApplier;
use Rovexo\Cbx\Model\ComponentBoot;

/**
 * sales_quote_item_qty_set_after: the one point every change of a cart line's quantity passes - cart page,
 * mini cart, REST, GraphQL, an order made in the admin.
 *
 * Where a ConfigBox question is the quantity ordered, the new quantity goes through that question and the
 * line gets the configuration and the price that belong to it (ConfigurationApplier::applyCartQuantity()).
 * Every other line is left alone.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CartQuantityChanged implements ObserverInterface
{
    /**
     * @var ConfigurationApplier
     */
    private $applier;

    /**
     * @var ComponentBoot
     */
    private $boot;

    /**
     * @param ConfigurationApplier $applier
     * @param ComponentBoot        $boot
     */
    public function __construct(ConfigurationApplier $applier, ComponentBoot $boot)
    {
        $this->applier = $applier;
        $this->boot = $boot;
    }

    /**
     * @param Observer $observer
     *
     * @return void
     *
     * @throws LocalizedException when the configuration does not take the quantity
     */
    public function execute(Observer $observer)
    {
        /** @var \Magento\Quote\Model\Quote\Item $item */
        $item = $observer->getEvent()->getItem();
        $product = $item->getProduct();

        if (!$product || !$item->getOptionByCode('option_ids')) {
            return;
        }

        // Magento sets the quantity of every line again whenever it checks a cart, also when one is only
        // read: nothing to do, unless an earlier change in this request was taken back.
        if (!$item->getData('configbox_quantity_applied')
            && $item->getId()
            && $item->getOrigData('qty') !== null
            && (float) $item->getOrigData('qty') === (float) $item->getQty()
        ) {
            return;
        }

        foreach (explode(',', (string) $item->getOptionByCode('option_ids')->getValue()) as $optionId) {
            $stored = $item->getOptionByCode('option_' . $optionId);
            $value = $stored ? (string) $stored->getValue() : '';

            // Only a ConfigBox option stores this; other options are not decoded twice.
            if (strpos($value, '"position_id"') === false) {
                continue;
            }

            // GraphQL and the command line get here without ConfigBox.
            if (!$this->boot->ensure('the quantity of a configured cart line, which keeps its configuration')) {
                return;
            }

            try {
                $new = $this->applier->applyCartQuantity($product, $value, (int) $item->getQty());
            } catch (LocalizedException $e) {
                // Magento's cart page saves the cart after a refusal too (Checkout\Cart\UpdatePost): without
                // this the refused quantity would stay on the line, at the price of the old one.
                if ($item->getOrigData('qty') !== null) {
                    $item->setData('qty', $item->getOrigData('qty'));
                }
                throw $e;
            }

            if ($new === null) {
                continue;
            }

            $stored->setValue($new);
            $item->setData('configbox_quantity_applied', true);

            // The price is worked out from the product's copy of the option.
            if ($product->getCustomOption('option_' . $optionId)) {
                $product->getCustomOption('option_' . $optionId)->setValue($new);
            }

            // What a reorder and "Edit" start from.
            $request = $item->getOptionByCode('info_buyRequest');
            $data = $request ? json_decode((string) $request->getValue(), true) : null;

            if (is_array($data)) {
                $data['options'][$optionId] = $new;
                $data['qty'] = $item->getQty();
                $request->setValue(json_encode($data));
            }
        }
    }
}
