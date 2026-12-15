<?php
namespace Rovexo\Cbx\Observer;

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
 * A guest's first request has no vary cookie and gets the default page. So when the STORE's mode
 * switches to on_request, flush the full-page cache once (bin/magento cache:clean full_page).
 */
class PricesOnRequestContext implements ObserverInterface
{
    const CONTEXT_KEY = 'cbx_prices_hidden';

    /** @var PricesOnRequest */
    private $gate;

    /** @var HttpContext */
    private $httpContext;

    public function __construct(PricesOnRequest $gate, HttpContext $httpContext)
    {
        $this->gate = $gate;
        $this->httpContext = $httpContext;
    }

    public function execute(Observer $observer)
    {
        $this->httpContext->setValue(self::CONTEXT_KEY, $this->gate->hidesPrices() ? 1 : 0, 0);
    }
}
