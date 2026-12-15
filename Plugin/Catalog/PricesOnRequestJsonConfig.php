<?php
namespace Rovexo\Cbx\Plugin\Catalog;

use Magento\Catalog\Block\Product\View;
use Rovexo\Cbx\Model\PricesOnRequest;

/**
 * The product page's price config (the JSON its price-box and option scripts start from) carries the
 * catalog price in figures. For a ConfigBox product whose price this customer may not see, it goes
 * out without them: no amounts, no tier prices.
 *
 * @see PricesOnRequest
 */
class PricesOnRequestJsonConfig
{
    /** @var PricesOnRequest */
    private $gate;

    public function __construct(PricesOnRequest $gate)
    {
        $this->gate = $gate;
    }

    /**
     * @param View   $subject
     * @param string $result
     * @return string
     */
    public function afterGetJsonConfig(View $subject, $result)
    {
        if (!$this->gate->hidesPriceOf($subject->getProduct())) {
            return $result;
        }

        $config = json_decode((string) $result, true);
        if (!is_array($config)) {
            return $result;
        }

        $config['prices'] = [];
        unset($config['tierPrices']);

        return json_encode($config);
    }
}
