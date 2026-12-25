<?php
namespace Rovexo\Cbx\Observer;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\PricesOnRequest;

/**
 * Puts the price gate into Magento's HTTP context, so the full-page cache keeps a page rendered
 * without prices apart from one rendered with them.
 *
 * Magento varies its cached pages by customer group, not by who someone works for: a sales partner's
 * employee is in the same group as any other customer, so without this the first visitor to render a
 * category page decided for everyone after - a partner's employee would get the cached figures, or a
 * customer the "Prices on request" note. Same mechanism as the customer group's own context value
 * (Magento\Customer\Model\App\Action\ContextPlugin): it ends up in the X-Magento-Vary cookie.
 *
 * Runs after InitKenedo (global, the same event), which binds ConfigBox's session to the signed-in
 * customer - the gate needs to know who that is.
 *
 * A guest's first request has no vary cookie and is looked up under the key without any vary. So a visitor who
 * is not signed in takes their own value as the default (all guests of a store view share it, from the store's
 * settings): a store that hides prices from guests still serves them cached pages without a cookie. Signed-in
 * customers keep the default 0, as their vary carries their customer group anyway. When the STORE's mode
 * switches to or from on_request, clean the full-page cache once (bin/magento cache:clean full_page).
 */
class PricesOnRequestContext implements ObserverInterface
{
    const CONTEXT_KEY = 'cbx_prices_hidden';

    /** @var PricesOnRequest */
    private $gate;

    /** @var HttpContext */
    private $httpContext;

    /** @var CustomerSession */
    private $customerSession;

    public function __construct(PricesOnRequest $gate, HttpContext $httpContext, CustomerSession $customerSession)
    {
        $this->gate = $gate;
        $this->httpContext = $httpContext;
        $this->customerSession = $customerSession;
    }

    public function execute(Observer $observer)
    {
        $value = $this->gate->hidesPrices() ? 1 : 0;

        $this->httpContext->setValue(self::CONTEXT_KEY, $value, $this->customerSession->isLoggedIn() ? 0 : $value);
    }
}
