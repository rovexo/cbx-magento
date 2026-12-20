<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\BuyingOptions;
use Rovexo\Cbx\Model\Prepare;

/**
 * Puts what the visitor may do with ConfigBox products (Model\BuyingOptions for the person: order, ask for a
 * quote, sign in first) into Magento's HTTP context, so the full-page cache keeps the product pages apart that
 * show "Add to Cart", "Add to a quote" or neither. Magento varies its cached pages by Magento's customer group;
 * ConfigBox's customer group is a different one (and a company's member has the company's), so without this the
 * first visitor to render a product page would decide its buttons for everyone after.
 *
 * On a product page it also asks for the page's product, here at the start of the request: when the page's
 * block draws the buttons, Magento has taken the customer out of the session already (see Model\BuyingOptions).
 *
 * Same mechanism as Observer\PricesOnRequestContext, and after Observer\InitKenedo for the same reason. The
 * default is what a store without Commerce answers, so such a store's cache keys stay as they were.
 */
class BuyingOptionsContext implements ObserverInterface
{
    const CONTEXT_KEY = 'cbx_buying';

    const DEFAULT_VALUE = 'o1q0l0';

    /** @var BuyingOptions */
    private $buyingOptions;

    /** @var HttpContext */
    private $httpContext;

    /** @var Prepare */
    private $prepare;

    public function __construct(BuyingOptions $buyingOptions, HttpContext $httpContext, Prepare $prepare)
    {
        $this->buyingOptions = $buyingOptions;
        $this->httpContext = $httpContext;
        $this->prepare = $prepare;
    }

    public function execute(Observer $observer)
    {
        $options = $this->buyingOptions->forProduct(0);
        $value = 'o' . (int) $options->mayOrder . 'q' . (int) $options->mayQuote . 'l' . (int) $options->needsLogin;

        $this->httpContext->setValue(self::CONTEXT_KEY, $value, self::DEFAULT_VALUE);

        $request = $observer->getEvent()->getRequest();
        if ($request && $request->getFullActionName() === 'catalog_product_view') {
            $cbProductId = (int) $this->prepare->getCbProductId((int) $request->getParam('id'));
            if ($cbProductId > 0) {
                $this->buyingOptions->forProduct($cbProductId);
            }
        }
    }
}
