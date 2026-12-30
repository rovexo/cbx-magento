<?php
namespace Rovexo\Cbx\Model\ComponentObserver;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\HostOrder\LineNet;

/**
 * A ConfigBox observer (KenedoObserver) the module registers itself (Observer\InitKenedo): an employee's monthly order
 * limit counts the orders the person made in Magento's own checkout too (event onCbxMonthlyOrderedNet, fired where the
 * company has a monthly limit; $net arrives with the sum of ConfigBox's orders).
 *
 * What counts, as for ConfigBox's own orders on every platform:
 *  - the orders of the person's Magento account (cbx_party.platform_user_id) since $sinceUtc (Magento keeps UTC);
 *  - net of the lines without shipping, after discounts, in the base currency: per line row total less its discount,
 *    with the discount's tax put back where the discount was taken from a price that includes tax. The line that carries
 *    the price counts, by Magento's own rule (Sales\Model\Order\Item::isChildrenCalculated()): a bundle with dynamic
 *    prices by its parts, which also carry its discount; everything else by its top line (a configurable's part is 0);
 *  - not cancelled ones, and not those still waiting for their online payment (pending_payment);
 *  - not the mirrors of ConfigBox's orders (cbx_order.host_order_ref): those are in $net already;
 *  - not the orders the store's staff placed for the person in the back office (sales_order.cbx_placed_in_admin);
 *  - a refund does not lower it, as with ConfigBox's own orders.
 *
 * Never fatal: an error leaves $net as it came and is logged.
 *
 * TO CHANGE IT: name a subclass of your own in your module's di.xml (Observer\InitKenedo's argument componentObservers,
 * item `hostOrderTotals`) and override getStatesLeftOut() or getSelect(); an observer of your own in the customization
 * folder runs before this one and can change $net as well.
 */
class HostOrderTotals
{
    /**
     * @param int $partyId The person
     * @param string $sinceUtc 'Y-m-01 00:00:00', UTC
     * @param float $net The month's total so far, base currency
     * @return void
     */
    public function onCbxMonthlyOrderedNet($partyId, $sinceUtc, &$net)
    {
        try {
            $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
            $connection = $resource->getConnection();
            $customerId = (int) $connection->fetchOne(
                $connection->select()->from($resource->getTableName('cbx_party'), 'platform_user_id')->where('id = ?', (int) $partyId)
            );
            if ($customerId <= 0) {
                return;
            }
            $net = (float) $net + LineNet::sum($connection->fetchAll($this->getSelect($resource, $customerId, (string) $sinceUtc)));
        } catch (\Throwable $e) {
            ObjectManager::getInstance()->get(LoggerInterface::class)
                ->error('ConfigBox: the Magento orders of person ' . (int) $partyId . ' were not counted for the monthly limit: ' . $e->getMessage());
        }
    }

    /**
     * @param ResourceConnection $resource
     * @param int $customerId
     * @param string $sinceUtc
     * @return \Magento\Framework\DB\Select The lines of the orders that count, in the shape LineNet::sum() takes
     */
    protected function getSelect(ResourceConnection $resource, $customerId, $sinceUtc)
    {
        $connection = $resource->getConnection();
        // ConfigBox's tables are utf8mb4_unicode_ci, Magento's often utf8mb4_general_ci: the order's number is converted,
        // or MySQL refuses to compare them (Illegal mix of collations)
        $mirror = $connection->select()->from(['m' => $resource->getTableName('cbx_order')], [new \Zend_Db_Expr('1')])
            ->where('m.host_order_ref = CONVERT(o.increment_id USING utf8mb4) COLLATE utf8mb4_unicode_ci');
        return $connection->select()
            ->from(['o' => $resource->getTableName('sales_order')], [])
            ->join(['i' => $resource->getTableName('sales_order_item')], 'i.order_id = o.entity_id', [
                'item_id' => 'i.item_id', 'parent_item_id' => 'i.parent_item_id', 'product_options' => 'i.product_options',
                'row_total' => 'i.base_row_total', 'discount' => 'i.base_discount_amount', 'discount_tax' => 'i.base_discount_tax_compensation_amount',
            ])
            ->where('o.customer_id = ?', (int) $customerId)
            ->where('o.created_at >= ?', $sinceUtc)
            ->where('o.state NOT IN (?)', $this->getStatesLeftOut())
            ->where('o.cbx_placed_in_admin = 0')
            ->where('NOT EXISTS (?)', $mirror);
    }

    /**
     * @return string[] Magento order states that do not count
     */
    protected function getStatesLeftOut()
    {
        return ['canceled', 'pending_payment'];
    }
}
