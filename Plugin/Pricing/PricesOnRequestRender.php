<?php
namespace Rovexo\Cbx\Plugin\Pricing;

use Magento\Framework\Pricing\Render;
use Magento\Framework\Pricing\SaleableInterface;
use Rovexo\Cbx\Model\PricesOnRequest;

/**
 * Magento's price boxes (category lists, product page, widgets) for a ConfigBox product whose price
 * this customer may not see: the note "Prices on request" in their place, or nothing where the
 * customer group may not see prices. The figure never reaches the page.
 *
 * @see PricesOnRequest
 */
class PricesOnRequestRender
{
    /** @var PricesOnRequest */
    private $gate;

    public function __construct(PricesOnRequest $gate)
    {
        $this->gate = $gate;
    }

    /**
     * @param Render            $subject
     * @param callable          $proceed
     * @param string            $priceCode
     * @param SaleableInterface $saleableItem
     * @param array             $arguments
     * @return string
     */
    public function aroundRender(Render $subject, callable $proceed, $priceCode, SaleableInterface $saleableItem, array $arguments = [])
    {
        if ($this->gate->hidesPriceOf($saleableItem)) {
            return $this->gate->noteHtml();
        }

        return $proceed($priceCode, $saleableItem, $arguments);
    }
}
