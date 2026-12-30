<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Plugin\Sales\ColleagueOrderView;

/**
 * Magento's order pages inside the frame of ConfigBox's customer area come without the shop's header, footer and
 * account navigation: the layout handle `cbx_framed_order` (view/frontend/layout/cbx_framed_order.xml) takes them away,
 * and a theme or a store can change what it leaves by a layout file of the same name.
 *
 * A page counts as framed when the customer area's link says so (`cbx_frame=1`) or the browser says it loads the page
 * into a frame (`Sec-Fetch-Dest: iframe`) - so the pages Magento's view links to (invoices, shipments) stay framed
 * without a change to Magento's links. Only for the sales order pages; nothing else is changed.
 */
class FramedOrderPage implements ObserverInterface
{
    /** The layout handle of a framed order page */
    public const HANDLE = 'cbx_framed_order';

    /** @var RequestInterface */
    protected $request;

    public function __construct(RequestInterface $request)
    {
        $this->request = $request;
    }

    public function execute(Observer $observer)
    {
        if (!$this->isFramedOrderPage()) {
            return;
        }

        $layout = $observer->getEvent()->getData('layout');

        if ($layout) {
            $layout->getUpdate()->addHandle(self::HANDLE);
        }
    }

    protected function isFramedOrderPage(): bool
    {
        if ($this->request->getModuleName() !== 'sales' || $this->request->getControllerName() !== 'order') {
            return false;
        }

        if ((string) $this->request->getParam(ColleagueOrderView::FRAME_PARAMETER) === '1') {
            return true;
        }

        return method_exists($this->request, 'getHeader') && strtolower((string) $this->request->getHeader('Sec-Fetch-Dest')) === 'iframe';
    }
}
