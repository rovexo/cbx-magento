<?php
namespace Rovexo\Cbx\Plugin\CustomerData;

use Magento\Checkout\CustomerData\Cart;
use Rovexo\Cbx\Model\Prepare;
use Rovexo\Cbx\Model\PricesOnRequest;

/**
 * The mini cart (Magento's `cart` customer-data section) for a customer who may not see ConfigBox
 * prices, or with a product whose "Show Prices" switch is off: no figure for such a line, and no
 * subtotal while one is in the cart - the note (if any) stands where the subtotal would.
 * Plain Magento lines keep their prices.
 *
 * @see PricesOnRequest
 */
class PricesOnRequestMinicart
{
    /** @var PricesOnRequest */
    private $gate;

    /** @var Prepare */
    private $prepare;

    public function __construct(PricesOnRequest $gate, Prepare $prepare)
    {
        $this->gate = $gate;
        $this->prepare = $prepare;
    }

    /**
     * @param Cart  $subject
     * @param array $result
     * @return array
     */
    public function afterGetSectionData(Cart $subject, $result)
    {
        if (!is_array($result) || empty($result['items']) || !is_array($result['items'])) {
            return $result;
        }

        $hidesALine = false;

        foreach ($result['items'] as $i => $item) {
            if (!$this->isConfigboxLine($item) || !$this->hidesPricesOf($item)) {
                continue;
            }
            $hidesALine = true;
            $result['items'][$i]['product_price'] = '';
            $result['items'][$i]['product_price_value'] = null;
        }

        if ($hidesALine) {
            $note = $this->gate->noteHtml();
            $result['subtotal'] = $note;
            $result['subtotal_incl_tax'] = $note;
            $result['subtotal_excl_tax'] = $note;
            $result['subtotalAmount'] = null;
        }

        return $result;
    }

    /**
     * @param array $item A mini cart item of a ConfigBox product
     * @return bool
     */
    private function hidesPricesOf(array $item): bool
    {
        return $this->gate->hidesPrices()
            || $this->gate->hidesPricesOfConfigboxProduct((int) $this->prepare->getCbProductId((int) ($item['product_id'] ?? 0)));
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
