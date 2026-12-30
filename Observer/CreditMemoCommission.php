<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\ComponentBoot;

/**
 * A credit memo is saved (sales_order_creditmemo_save_commit_after: after its transaction, so a failure here never
 * undoes it): ConfigBox learns what was refunded of an order that has a mirror (cbx_order.host_order_ref), and with the
 * setting "Deduct the commission of refunds" (partner_refund_deduction) takes the refund's share of the sales partner's
 * commission off future commissions (Rovexo\CbxCore\Sales\Commission\RefundDeductions::recordOfHostOrder(), which asks
 * the setting itself and books one credit memo once).
 *
 * The refunded net: the credit memo's lines without shipping, adjustment refund or fee, after discounts, in the base
 * currency - row total less its discount, the discount's tax put back where the discount came off a price with tax.
 * The line that carries the price counts, by Magento's own rule (Model\HostOrder\LineNet).
 *
 * Only a credit memo just created is booked (Observer\CreditMemoCreated marks it before its first save): one made while
 * the setting was off and saved again later for another reason stays as it was, as the setting promises.
 *
 * The refunded pieces per line of the mirror go along where every refunded item can be matched to one (the partner's
 * rate can differ per product): an item of an order the module placed from a quote carries the quote line in its
 * ConfigBox option (cbx_quote_line_id, Model\HostOrder\AgentOrderPlacer::configInfo()), and the mirror's line was
 * cloned from it (cbx_order_line.origin_line_item_id). If one item cannot be matched, none go along: the component then
 * takes the refund's share of the net.
 *
 * A credit memo saved as cancelled takes its deduction back (RefundDeductions::forget()).
 *
 * Orders without a mirror carry no ConfigBox commission: they cost one query and do not start ConfigBox.
 * Never fatal: an error is logged, the credit memo stays.
 *
 * TO CHANGE IT: name a subclass in your module's di.xml (preference for this class) and override getRefundedNet().
 */
class CreditMemoCommission implements ObserverInterface
{
    /** @var ResourceConnection */
    protected $resource;

    /** @var ComponentBoot */
    protected $boot;

    /** @var LoggerInterface */
    protected $logger;

    public function __construct(ResourceConnection $resource, ComponentBoot $boot, LoggerInterface $logger)
    {
        $this->resource = $resource;
        $this->boot = $boot;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        $creditMemo = $observer->getEvent()->getData('creditmemo');
        if (!$creditMemo || !$creditMemo->getId() || !$creditMemo->getOrder()) {
            return;
        }
        $orderRef = (string) $creditMemo->getOrder()->getIncrementId();
        $justCreated = (bool) $creditMemo->getData(CreditMemoCreated::FLAG);
        $creditMemo->unsetData(CreditMemoCreated::FLAG);
        $memoRef = (string) $creditMemo->getIncrementId();

        try {
            if (!$this->hasMirror($orderRef) || !$this->boot->ensure('the commission of credit memo ' . $memoRef . ', not deducted')) {
                return;
            }
            $refundedOn = substr((string) ($creditMemo->getCreatedAt() ?: gmdate('Y-m-d H:i:s')), 0, 10);
            $deductions = \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Sales\Commission\RefundDeductions::class);
            // A cancelled credit memo gives the commission back
            if ((int) $creditMemo->getState() === \Magento\Sales\Model\Order\Creditmemo::STATE_CANCELED) {
                $deductions->forget(\Rovexo\CbxCore\Sales\Commission\RefundDeductions::SOURCE_HOST, $memoRef);
                return;
            }
            if (!$justCreated || !$this->hasRefundedItems($creditMemo)) {
                return;
            }
            $deductions->recordOfHostOrder(
                $orderRef,
                $memoRef,
                $this->getRefundedNet((int) $creditMemo->getId()),
                $refundedOn,
                $this->getLineQuantities($creditMemo, $orderRef)
            );
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: the commission of credit memo ' . $memoRef . ' (order ' . $orderRef . ') was not deducted: ' . $e->getMessage());
        }
    }

    /**
     * A credit memo of shipping or an adjustment only refunds no goods: it deducts nothing.
     *
     * @param \Magento\Sales\Model\Order\Creditmemo $creditMemo
     * @return bool
     */
    protected function hasRefundedItems($creditMemo)
    {
        foreach ($creditMemo->getAllItems() as $item) {
            if ((float) $item->getQty() > 0 && $item->getOrderItem() && !$item->getOrderItem()->getParentItemId()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param \Magento\Sales\Model\Order\Creditmemo $creditMemo
     * @param string $orderRef
     * @return array<int, float> cbx_order_line.id of the mirror => refunded pieces; empty unless every refunded item matched
     */
    protected function getLineQuantities($creditMemo, $orderRef)
    {
        $connection = $this->resource->getConnection();
        $mirrorId = (int) $connection->fetchOne(
            $connection->select()->from($this->resource->getTableName('cbx_order'), 'id')->where('host_order_ref = ?', $orderRef)->limit(1)
        );
        $quantities = [];
        foreach ($creditMemo->getAllItems() as $item) {
            $orderItem = $item->getOrderItem();
            if ((float) $item->getQty() <= 0 || !$orderItem || $orderItem->getParentItemId()) {
                continue;
            }
            $quoteLineId = $this->getQuoteLineId($orderItem);
            $lineId = $quoteLineId ? (int) $connection->fetchOne(
                $connection->select()->from($this->resource->getTableName('cbx_order_line'), 'id')
                    ->where('order_id = ?', $mirrorId)->where('origin_line_item_id = ?', $quoteLineId)->limit(1)
            ) : 0;
            if ($lineId <= 0) {
                return [];
            }
            $quantities[$lineId] = ($quantities[$lineId] ?? 0.0) + (float) $item->getQty();
        }
        return $quantities;
    }

    /**
     * @param \Magento\Sales\Model\Order\Item $orderItem
     * @return int The quote line its ConfigBox option names, 0 for none
     */
    protected function getQuoteLineId($orderItem)
    {
        $options = $orderItem->getProductOptions();
        $values = $options['info_buyRequest']['options'] ?? [];
        foreach ((array) $values as $value) {
            $info = is_string($value) ? json_decode($value, true) : null;
            if (is_array($info) && !empty($info['cbx_quote_line_id'])) {
                return (int) $info['cbx_quote_line_id'];
            }
        }
        return 0;
    }

    /**
     * Read from the stored lines, not from the object the event carries.
     *
     * @param int $creditMemoId
     * @return float Base currency
     */
    protected function getRefundedNet($creditMemoId)
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['c' => $this->resource->getTableName('sales_creditmemo_item')], [
                'item_id' => 'c.order_item_id', 'row_total' => 'c.base_row_total', 'discount' => 'c.base_discount_amount',
                'discount_tax' => 'c.base_discount_tax_compensation_amount',
            ])
            ->join(['i' => $this->resource->getTableName('sales_order_item')], 'i.item_id = c.order_item_id', [
                'parent_item_id' => 'i.parent_item_id', 'product_options' => 'i.product_options',
            ])
            ->where('c.parent_id = ?', (int) $creditMemoId);
        return \Rovexo\Cbx\Model\HostOrder\LineNet::sum($connection->fetchAll($select));
    }

    /**
     * @param string $incrementId
     * @return bool False as well where ConfigBox's table is not there
     */
    protected function hasMirror($incrementId)
    {
        if ($incrementId === '') {
            return false;
        }
        try {
            $connection = $this->resource->getConnection();
            return (bool) $connection->fetchOne(
                $connection->select()->from($this->resource->getTableName('cbx_order'), 'id')->where('host_order_ref = ?', $incrementId)->limit(1)
            );
        } catch (\Throwable $e) {
            return false;
        }
    }
}
