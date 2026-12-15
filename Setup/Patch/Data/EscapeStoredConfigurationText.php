<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Orders placed before CbConfigurator::getFormattedOptionValue() escaped the configuration text keep
 * it as raw customer input in sales_order_item.product_options: Magento copies the option type's
 * formatted value there at checkout ('value', 'print_value'), and the order, invoice, shipment and
 * credit memo e-mails print that stored copy with nl2br() under @noEscape. A text answer like
 * <a href=...> or <img onerror=...> was markup in every re-sent mail and in the admin order view.
 *
 * This rewrites the stored copy of every ConfigBox option to the escaped text, exactly what a new
 * order stores now. Only where the stored value IS the raw text of the option's own configuration
 * (option_value's formattedOptionValue): a value written by a store's overrideGetFormattedOptionValue()
 * differs from it and is left alone, and a value already escaped differs from it too - so running it
 * again changes nothing.
 */
class EscapeStoredConfigurationText implements DataPatchInterface
{
    private const BATCH = 500;

    /** @var ModuleDataSetupInterface */
    private $setup;

    /** @var Json */
    private $json;

    public function __construct(ModuleDataSetupInterface $setup, Json $json)
    {
        $this->setup = $setup;
        $this->json = $json;
    }

    public function apply()
    {
        $connection = $this->setup->getConnection();
        $table = $this->setup->getTable('sales_order_item');
        $lastId = 0;

        do {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($table, ['item_id', 'product_options'])
                    ->where('item_id > ?', $lastId)
                    ->where('product_options LIKE ?', '%configbox%')
                    ->order('item_id ASC')
                    ->limit(self::BATCH)
            );

            foreach ($rows as $row) {
                $lastId = (int) $row['item_id'];
                $rewritten = $this->rewrite((string) $row['product_options']);
                if ($rewritten !== null) {
                    $connection->update($table, ['product_options' => $rewritten], ['item_id = ?' => $lastId]);
                }
            }
        } while (count($rows) === self::BATCH);

        return $this;
    }

    /**
     * @param string $serialized
     * @return string|null The rewritten product_options, or null when nothing changes
     */
    private function rewrite($serialized)
    {
        try {
            $options = $this->json->unserialize($serialized);
        } catch (\InvalidArgumentException $e) {
            return null;
        }

        if (!is_array($options) || empty($options['options']) || !is_array($options['options'])) {
            return null;
        }

        $changed = false;

        foreach ($options['options'] as $i => $option) {
            if (!is_array($option) || ($option['option_type'] ?? '') !== 'configbox' || !isset($option['option_value'])) {
                continue;
            }

            $configInfo = json_decode((string) $option['option_value'], true);
            if (!is_array($configInfo) || !isset($configInfo['formattedOptionValue'])) {
                continue;
            }

            $raw = (string) $configInfo['formattedOptionValue'];
            $escaped = htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            if ($raw === $escaped) {
                continue;
            }

            foreach (['value', 'print_value'] as $key) {
                if (isset($option[$key]) && (string) $option[$key] === $raw) {
                    $options['options'][$i][$key] = $escaped;
                    $changed = true;
                }
            }
        }

        return $changed ? $this->json->serialize($options) : null;
    }

    public static function getDependencies()
    {
        return [];
    }

    /**
     * Its name before the module was renamed Rovexo_Cbx (2026-12-15): a database that applied it then does
     * not apply it again.
     */
    public function getAliases()
    {
        return ['Rovexo\\Configbox\\Setup\\Patch\\Data\\EscapeStoredConfigurationText'];
    }
}
