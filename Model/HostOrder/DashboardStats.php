<?php

namespace Rovexo\Cbx\Model\HostOrder;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order\Config as OrderConfig;

/**
 * The ConfigBox dashboard's order figures on Magento, where Magento runs checkout and ConfigBox's own
 * order tables stay empty: Magento orders that carry at least one configured item.
 *
 * A configured item is an order item whose product option has the module's own option type,
 * `configbox`. Magento copies the option into sales_order_item.product_options as
 * `"option_type":"configbox"`, which is what the filter looks for. Net value is the configured
 * items' base row total less their base discount: no tax, no shipping, in the base currency.
 * That is the same figure as the classic tables give (price_net * quantity).
 *
 * Times are UTC, as Magento stores created_at, and as the dashboard computes its ranges.
 */
class DashboardStats
{
    private const CONFIGURED_ITEM = '%"option_type":"configbox"%';

    /** @var ResourceConnection */
    private $resource;
    /** @var OrderConfig */
    private $orderConfig;

    public function __construct(ResourceConnection $resource, OrderConfig $orderConfig)
    {
        $this->resource = $resource;
        $this->orderConfig = $orderConfig;
    }

    /**
     * Orders with configured items created in [$from, $to), $to null for "until now".
     *
     * @param string      $from Y-m-d H:i:s, UTC
     * @param string|null $to
     * @return int
     */
    public function countOrders($from, $to = null)
    {
        $connection = $this->resource->getConnection('sales');
        $select = $this->configuredOrders()
            ->reset(Select::COLUMNS)
            ->columns(['n' => new \Zend_Db_Expr('COUNT(*)')])
            ->where('o.created_at >= ?', (string) $from);
        if ($to !== null) {
            $select->where('o.created_at < ?', (string) $to);
        }
        return (int) $connection->fetchOne($select);
    }

    /**
     * The configured items' net value in [$from, $to), base currency.
     *
     * @param string      $from
     * @param string|null $to
     * @return float
     */
    public function netValue($from, $to = null)
    {
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->from(['i' => $this->resource->getTableName('sales_order_item', 'sales')], [])
            ->join(['o' => $this->resource->getTableName('sales_order', 'sales')], 'o.entity_id = i.order_id', [])
            ->columns(['v' => new \Zend_Db_Expr('COALESCE(SUM(i.base_row_total - COALESCE(i.base_discount_amount, 0)), 0)')])
            ->where('i.parent_item_id IS NULL')
            ->where('i.product_options LIKE ?', self::CONFIGURED_ITEM)
            ->where('o.created_at >= ?', (string) $from);
        if ($to !== null) {
            $select->where('o.created_at < ?', (string) $to);
        }
        return (float) $connection->fetchOne($select);
    }

    /**
     * Orders with configured items per ISO week since $since.
     *
     * @param string $since Y-m-d
     * @return int[] YEARWEEK(created_at, 3) => count
     */
    public function weeklyCounts($since)
    {
        $connection = $this->resource->getConnection('sales');
        $select = $this->configuredOrders()
            ->reset(Select::COLUMNS)
            ->columns([
                'yearweek' => new \Zend_Db_Expr('YEARWEEK(o.created_at, 3)'),
                'n' => new \Zend_Db_Expr('COUNT(*)'),
            ])
            ->where('o.created_at >= ?', (string) $since)
            ->group(new \Zend_Db_Expr('YEARWEEK(o.created_at, 3)'));

        $counts = [];
        foreach ($connection->fetchAll($select) as $row) {
            $counts[(string) $row['yearweek']] = (int) $row['n'];
        }
        return $counts;
    }

    /**
     * The latest orders with configured items, newest first.
     *
     * @param int $limit
     * @return array[] entityId, number, createdOn (UTC), statusLabel, customerName, netTotal (configured items only)
     */
    public function recent($limit)
    {
        $connection = $this->resource->getConnection('sales');
        $itemTable = $this->resource->getTableName('sales_order_item', 'sales');
        $net = $connection->select()
            ->from(['ni' => $itemTable], [new \Zend_Db_Expr('COALESCE(SUM(ni.base_row_total - COALESCE(ni.base_discount_amount, 0)), 0)')])
            ->where('ni.order_id = o.entity_id')
            ->where('ni.parent_item_id IS NULL')
            ->where('ni.product_options LIKE ?', self::CONFIGURED_ITEM);

        $select = $this->configuredOrders()
            ->reset(Select::COLUMNS)
            ->columns([
                'entity_id' => 'o.entity_id',
                'increment_id' => 'o.increment_id',
                'created_at' => 'o.created_at',
                'status' => 'o.status',
                'customer_firstname' => 'o.customer_firstname',
                'customer_lastname' => 'o.customer_lastname',
                'net_total' => new \Zend_Db_Expr('(' . $net . ')'),
            ])
            ->order('o.created_at DESC')
            ->order('o.entity_id DESC')
            ->limit(max(1, (int) $limit));

        $labels = $this->orderConfig->getStatuses();
        $orders = [];
        foreach ($connection->fetchAll($select) as $row) {
            $status = (string) $row['status'];
            $orders[] = [
                'entityId' => (int) $row['entity_id'],
                'number' => (string) $row['increment_id'],
                'createdOn' => (string) $row['created_at'],
                'statusLabel' => isset($labels[$status]) ? (string) $labels[$status] : $status,
                'customerName' => trim($row['customer_firstname'] . ' ' . $row['customer_lastname']),
                'netTotal' => (float) $row['net_total'],
            ];
        }
        return $orders;
    }

    /**
     * sales_order rows with at least one configured item.
     *
     * @return Select
     */
    private function configuredOrders()
    {
        $connection = $this->resource->getConnection('sales');
        $itemTable = $this->resource->getTableName('sales_order_item', 'sales');
        $hasConfigured = $connection->select()
            ->from(['ci' => $itemTable], [new \Zend_Db_Expr('1')])
            ->where('ci.order_id = o.entity_id')
            ->where('ci.product_options LIKE ?', self::CONFIGURED_ITEM);

        return $connection->select()
            ->from(['o' => $this->resource->getTableName('sales_order', 'sales')], [])
            ->where('EXISTS (' . $hasConfigured . ')');
    }
}
