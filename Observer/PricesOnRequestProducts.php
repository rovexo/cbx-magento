<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\PricesOnRequest;

/**
 * Marks ConfigBox products whose price this customer may not see with Magento's own `can_show_price`
 * flag, on the product page and in product lists. Magento's templates that read the flag (the
 * opengraph price meta, AbstractProduct::getCanShowProductPrice(), the old price block) then leave the
 * figure out by themselves; the price boxes are handled by Plugin\Pricing\PricesOnRequestRender.
 *
 * @see PricesOnRequest
 */
class PricesOnRequestProducts implements ObserverInterface
{
    /** @var PricesOnRequest */
    private $gate;

    public function __construct(PricesOnRequest $gate)
    {
        $this->gate = $gate;
    }

    public function execute(Observer $observer)
    {
        $products = [];

        if ($observer->getEvent()->getProduct()) {
            $products[] = $observer->getEvent()->getProduct();
        }

        if ($observer->getEvent()->getCollection()) {
            foreach ($observer->getEvent()->getCollection() as $product) {
                $products[] = $product;
            }
        }

        foreach ($products as $product) {
            if ($this->gate->hidesPriceOf($product)) {
                $product->setCanShowPrice(false);
            }
        }
    }
}
