<?php
namespace Rovexo\Cbx\Plugin\CustomerData;

use Magento\Checkout\CustomerData\Cart;
use Rovexo\Cbx\Model\PricesOnRequest;

/**
 * The mini cart (Magento's `cart` customer-data section) for a customer who may not see ConfigBox
 * prices: no figure for a ConfigBox line, and no subtotal while one is in the cart - the note stands
 * where the subtotal would. Plain Magento lines keep their prices.
 *
 * @see PricesOnRequest
 */
class PricesOnRequestMinicart
{
    /** @var PricesOnRequest */
    private $gate;

    public function __construct(PricesOnRequest $gate)
    {
        $this->gate = $gate;
    }

    /**
     * @param Cart  $subject
     * @param array $result
     * @return array
     */
    public function afterGetSectionData(Cart $subject, $result)
    {
        if (!is_array($result) || empty($result['items']) || !is_array($result['items']) || !$this->gate->hidesPrices()) {
            return $result;
        }

        $hasConfigboxLine = false;

        foreach ($result['items'] as $i => $item) {
            if (!$this->isConfigboxLine($item)) {
                continue;
            }
            $hasConfigboxLine = true;
            $result['items'][$i]['product_price'] = '';
            $result['items'][$i]['product_price_value'] = null;
        }

        if ($hasConfigboxLine) {
            $note = $this->gate->noteHtml();
            $result['subtotal'] = $note;
            $result['subtotal_incl_tax'] = $note;
            $result['subtotal_excl_tax'] = $note;
            $result['subtotalAmount'] = null;
        }

        return $result;
    }

    /**
     * @param mixed $item A mini cart item (DefaultItem::getItemData())
     * @return bool
     */
    private function isConfigboxLine($item): bool
    {
        foreach (($item['options'] ?? []) as $option) {
            if (is_array($option) && ($option['option_type'] ?? '') === 'configbox') {
                return true;
            }
        }

        return false;
    }
}
