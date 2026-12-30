<?php
namespace Rovexo\Cbx\Plugin\Sales;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\RequestInterface;
use Magento\Sales\Controller\AbstractController\OrderViewAuthorizationInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Rovexo\Cbx\Model\AccountOrders\Colleagues;

/**
 * Lets a company colleague see an order in Magento's own order view, inside the frame of ConfigBox's customer area.
 *
 * Magento shows an order only to the customer who placed it (OrderViewAuthorization). ConfigBox's customer area lists
 * the orders of a person's company, and opens Magento's view of one in a frame: this says yes there too, when
 *
 * - the request is the frame's (parameter `cbx_frame=1`, which only the customer area's links carry) - or one of the
 *   pages Magento's view links to for an order opened so before in this session (its invoices, its printout),
 * - it only looks: the order, its invoices, shipments and credit memos, and their printouts - never "Reorder", which
 *   would put somebody else's lines in this cart,
 * - the order's status is one Magento shows customers, and
 * - both customers are approved members of one ConfigBox company (Model\AccountOrders\Colleagues).
 *
 * Where another module put its own check in place of Magento's, it says no first and this plugin's yes comes on
 * top of it all the same; a module that must keep colleagues out can say no after this plugin (a later sort order).
 */
class ColleagueOrderView
{
    /** The actions that only show an order (sales_order_*); "reorder" is not among them on purpose */
    protected const LOOKING = ['view', 'invoice', 'shipment', 'creditmemo', 'print', 'printinvoice', 'printshipment', 'printcreditmemo'];

    /** The parameter of the customer area's frame */
    public const FRAME_PARAMETER = 'cbx_frame';

    /** The customer session's list of colleagues' orders opened in the frame */
    protected const SESSION_KEY = 'cbx_framed_colleague_orders';

    /** @var CustomerSession */
    protected $customerSession;

    /** @var RequestInterface */
    protected $request;

    /** @var OrderConfig */
    protected $orderConfig;

    /** @var Colleagues */
    protected $colleagues;

    public function __construct(
        CustomerSession $customerSession,
        RequestInterface $request,
        OrderConfig $orderConfig,
        Colleagues $colleagues
    ) {
        $this->customerSession = $customerSession;
        $this->request = $request;
        $this->orderConfig = $orderConfig;
        $this->colleagues = $colleagues;
    }

    public function afterCanView(OrderViewAuthorizationInterface $subject, $result, Order $order)
    {
        if ($result || !$this->isLooking()) {
            return $result;
        }

        $orderId = (int) $order->getId();
        $opened = (array) $this->customerSession->getData(self::SESSION_KEY);
        $framed = (string) $this->request->getParam(self::FRAME_PARAMETER) === '1';

        if (!$framed && !\in_array($orderId, $opened, true)) {
            return $result;
        }

        if (!\in_array($order->getStatus(), $this->orderConfig->getVisibleOnFrontStatuses(), true)
            || !$this->colleagues->areColleagues((int) $this->customerSession->getCustomerId(), (int) $order->getCustomerId())) {
            return $result;
        }

        if (!\in_array($orderId, $opened, true)) {
            $opened[] = $orderId;
            $this->customerSession->setData(self::SESSION_KEY, \array_slice($opened, -50));
        }

        return true;
    }

    protected function isLooking(): bool
    {
        return $this->request->getModuleName() === 'sales'
            && $this->request->getControllerName() === 'order'
            && \in_array(strtolower((string) $this->request->getActionName()), self::LOOKING, true);
    }
}
