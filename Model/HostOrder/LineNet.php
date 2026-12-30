<?php
namespace Rovexo\Cbx\Model\HostOrder;

/**
 * The net of a Magento order's lines as ConfigBox counts it, without shipping, after discounts, base currency: per line
 * row total less its discount, with the discount's tax put back where the discount came off a price that includes tax.
 *
 * Only the lines that carry the price count, by Magento's own rule (Sales\Model\Order\Item::isChildrenCalculated()): a
 * bundle with dynamic prices ("product_calculations" = CALCULATE_CHILD) by its parts, which carry its price and its
 * discount, not by its top line; every other product by its top line (a configurable's part carries 0, a fixed bundle's
 * parts too).
 *
 * Used for the orders of an employee's month (Model\ComponentObserver\HostOrderTotals) and for what a credit memo refunds
 * (Observer\CreditMemoCommission).
 */
class LineNet
{
    /**
     * @param array<int, array<string, mixed>> $rows item_id, parent_item_id, product_options (the order line's, JSON),
     *                                               row_total, discount, discount_tax; credit memo rows carry the order
     *                                               line's item_id, parent_item_id and product_options
     * @return float
     */
    public static function sum(array $rows): float
    {
        $byChildren = [];
        foreach ($rows as $row) {
            if (empty($row['parent_item_id'])) {
                $byChildren[(int) $row['item_id']] = self::calculatedByChildren((string) ($row['product_options'] ?? ''));
            }
        }

        $net = 0.0;
        foreach ($rows as $row) {
            $parent = (int) ($row['parent_item_id'] ?? 0);
            $counts = $parent ? !empty($byChildren[$parent]) : empty($byChildren[(int) $row['item_id']]);
            if ($counts) {
                $net += (float) $row['row_total'] - (float) ($row['discount'] ?? 0) + (float) ($row['discount_tax'] ?? 0);
            }
        }

        return round($net, 4);
    }

    /**
     * @param string $productOptions
     * @return bool
     */
    protected static function calculatedByChildren($productOptions)
    {
        $options = $productOptions !== '' ? json_decode($productOptions, true) : null;
        return is_array($options) && isset($options['product_calculations'])
            && (int) $options['product_calculations'] === \Magento\Catalog\Model\Product\Type\AbstractType::CALCULATE_CHILD;
    }
}
