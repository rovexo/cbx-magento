<?php
namespace Rovexo\Cbx\Model;

use Magento\Catalog\Model\Product;

/**
 * ConfigBox's price gate, for the Magento side of the storefront.
 *
 * Where a customer's quote prices are "Released by staff" (the store's quote pricing mode, or the
 * sales partner the customer works for, is on_request) - or the customer group may not see prices -
 * ConfigBox shows no figure anywhere: ConfigboxConfiguratorApiHelper::canSeePricing() is the one gate.
 * On Magento the figures of a ConfigBox product also come from Magento itself: the catalog price on
 * category and product pages, the product page's price config, the opengraph meta, the mini cart.
 * Every Magento-side plugin asks this class, so they all follow the same gate as the component.
 *
 * A product's own switch "Show Prices" (ConfigboxConfiguratorApiHelper::mayShowPrices()) hides its figures
 * for everybody; hidesPricesOfConfigboxProduct() asks both.
 *
 * Only ConfigBox products are affected: they are what a quote prices. A plain Magento product keeps
 * its price.
 *
 * Never fatal: when ConfigBox cannot answer, prices stay as Magento shows them.
 */
class PricesOnRequest
{
    /** @var bool|null Memo of hidesPrices() for this request */
    private $hides = null;

    /**
     * @return bool Whether this customer may see no ConfigBox product price
     */
    public function hidesPrices(): bool
    {
        if ($this->hides !== null) {
            return $this->hides;
        }

        try {
            if (!class_exists(\ConfigboxConfiguratorApiHelper::class)) {
                return false;
            }
            return $this->hides = (\ConfigboxConfiguratorApiHelper::canSeePricing() == false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return string "Prices on request – …" where the customer's prices come with a quote, '' where
     *                the customer group may not see prices at all (nothing stands there, as before)
     */
    public function note(): string
    {
        try {
            if ($this->hidesPrices() && \ConfigboxConfiguratorApiHelper::showsPricesOnRequestNote()) {
                return (string) \KText::_('PRICES_ON_REQUEST_NOTE');
            }
        } catch (\Throwable $e) {
            // no note
        }

        return '';
    }

    /**
     * @return string The note as markup, in the component's own class (styled in general.css)
     */
    public function noteHtml(): string
    {
        $note = $this->note();

        return ($note === '') ? '' : '<span class="cb-prices-on-request">' . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /**
     * Both gates: what this customer may see, and the product's own "Show Prices" switch.
     *
     * @param int $cbProductId ConfigBox product id
     * @return bool Whether this customer may see no price of this ConfigBox product
     */
    public function hidesPricesOfConfigboxProduct(int $cbProductId): bool
    {
        if ($this->hidesPrices()) {
            return true;
        }

        try {
            return $cbProductId > 0
                && class_exists(\ConfigboxConfiguratorApiHelper::class)
                && \ConfigboxConfiguratorApiHelper::mayShowPrices($cbProductId) == false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param mixed $product A catalog product (or any saleable item)
     * @return bool Whether it is mapped to a ConfigBox product
     */
    public function isConfigboxProduct($product): bool
    {
        return $product instanceof Product && (int) $product->getData('configbox_product_id') > 0;
    }

    /**
     * @param mixed $product
     * @return bool Whether this product's price must not be shown to this customer
     */
    public function hidesPriceOf($product): bool
    {
        return $this->isConfigboxProduct($product)
            && $this->hidesPricesOfConfigboxProduct((int) $product->getData('configbox_product_id'));
    }
}
