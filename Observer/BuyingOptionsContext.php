<?php
namespace Rovexo\Cbx\Observer;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\BuyingOptions;
use Rovexo\Cbx\Model\ComponentObserver\PageCache;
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
 * Same mechanism as Observer\PricesOnRequestContext, and after Observer\InitKenedo for the same reason.
 *
 * THE DEFAULT. A value that equals its default stays out of the vary string, and a first request carries no vary
 * cookie: Magento looks such a request up under the key without any vary. So a visitor who is not signed in takes
 * their own value as the default - every guest of a store view gets the same answer from the store's settings, and
 * their pages are cached and found without a cookie. Were the default fixed, a store whose guests may ask for a
 * quote ('o1q1l0') would give every guest a vary cookie and every cookieless request (a first visit, a crawler)
 * would miss the cache. Signed-in customers keep the fixed default (what a store without Commerce answers): their
 * vary carries their customer group anyway, and among them the fixed default keeps the keys apart. When the store
 * changes what guests may do, clean the full-page cache once (bin/magento cache:clean full_page), as for
 * Observer\PricesOnRequestContext.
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

    /** @var CustomerSession */
    private $customerSession;

    public function __construct(BuyingOptions $buyingOptions, HttpContext $httpContext, Prepare $prepare, CustomerSession $customerSession)
    {
        $this->buyingOptions = $buyingOptions;
        $this->httpContext = $httpContext;
        $this->prepare = $prepare;
        $this->customerSession = $customerSession;
    }

    public function execute(Observer $observer)
    {
        $options = $this->buyingOptions->forProduct(0);
        $value = 'o' . (int) $options->mayOrder . 'q' . (int) $options->mayQuote . 'l' . (int) $options->needsLogin . $this->rightsVersion();

        $default = $this->customerSession->isLoggedIn() ? self::DEFAULT_VALUE : $value;

        $this->httpContext->setValue(self::CONTEXT_KEY, $value, $default);

        $request = $observer->getEvent()->getRequest();
        if ($request && $request->getFullActionName() === 'catalog_product_view') {
            $cbProductId = (int) $this->prepare->getCbProductId((int) $request->getParam('id'));
            if ($cbProductId > 0) {
                $this->buyingOptions->forProduct($cbProductId);
            }
        }
    }

    /**
     * Since when the customer groups' switches are as they are (Model\ComponentObserver\PageCache raises it when it
     * cleans the page cache): 'v' and the number, or nothing before the first change. A vary cookie of before names
     * an older value, under which no page is made any more.
     */
    protected function rightsVersion(): string
    {
        try {
            $version = \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Framework\Data\SystemVariables::class)->get(PageCache::RIGHTS_VERSION);
        } catch (\Throwable $e) {
            return '';
        }

        return ($version === null || $version === '') ? '' : 'v' . $version;
    }
}
