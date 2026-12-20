<?php
namespace Rovexo\Cbx\Plugin\Catalog;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductRender\FormattedPriceInfoInterface;
use Magento\Catalog\Api\Data\ProductRender\PriceInfoInterface;
use Magento\Catalog\Api\Data\ProductRenderInterface;
use Magento\Catalog\Ui\DataProvider\Product\ProductRenderCollectorComposite;
use Rovexo\Cbx\Model\PricesOnRequest;

/**
 * The data Magento's "Recently Viewed" and "Recently Compared" lists are drawn from - every product page
 * carries it for its own product, in figures. For a ConfigBox product whose price this customer may not
 * see it goes out with empty prices. The structure stays: the lists' scripts read every one of its keys.
 *
 * @see PricesOnRequest
 */
class PricesOnRequestProductRender
{
    /** @var PricesOnRequest */
    private $gate;

    public function __construct(PricesOnRequest $gate)
    {
        $this->gate = $gate;
    }

    /**
     * @param ProductRenderCollectorComposite $subject
     * @param mixed                           $result
     * @param ProductInterface                $product
     * @param ProductRenderInterface          $productRender
     * @return mixed
     */
    public function afterCollect(
        ProductRenderCollectorComposite $subject,
        $result,
        ProductInterface $product,
        ProductRenderInterface $productRender
    ) {
        $priceInfo = $productRender->getPriceInfo();

        if (!$priceInfo || !$this->gate->hidesPriceOf($product)) {
            return $result;
        }

        $this->emptyPrices($priceInfo);

        // What other Magento modules add (Tax, Weee, Msrp); each may be switched off in a store
        $more = $priceInfo->getExtensionAttributes();

        if ($more && method_exists($more, 'getTaxAdjustments') && $more->getTaxAdjustments()) {
            $this->emptyPrices($more->getTaxAdjustments());
        }
        if ($more && method_exists($more, 'setWeeeAdjustment')) {
            $more->setWeeeAdjustment('');
        }
        if ($more && method_exists($more, 'setWeeeAttributes')) {
            $more->setWeeeAttributes([]);
        }
        if ($more && method_exists($more, 'getMsrp') && $more->getMsrp()) {
            $more->getMsrp()->setMsrpPrice('');
        }

        return $result;
    }

    /**
     * @param PriceInfoInterface $prices
     * @return void
     */
    private function emptyPrices(PriceInfoInterface $prices): void
    {
        $prices->setFinalPrice(0);
        $prices->setMaxPrice(0);
        $prices->setMaxRegularPrice(0);
        $prices->setMinimalRegularPrice(0);
        $prices->setSpecialPrice(0);
        $prices->setMinimalPrice(0);
        $prices->setRegularPrice(0);

        if ($prices->getFormattedPrices()) {
            $this->emptyFormattedPrices($prices->getFormattedPrices());
        }
    }

    /**
     * @param FormattedPriceInfoInterface $prices
     * @return void
     */
    private function emptyFormattedPrices(FormattedPriceInfoInterface $prices): void
    {
        $prices->setFinalPrice('');
        $prices->setMaxPrice('');
        $prices->setMaxRegularPrice('');
        $prices->setMinimalRegularPrice('');
        $prices->setSpecialPrice('');
        $prices->setMinimalPrice('');
        $prices->setRegularPrice('');
    }
}
