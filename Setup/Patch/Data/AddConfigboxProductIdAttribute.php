<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Moves the Magento-product → ConfigBox-product mapping onto the product itself.
 *
 * It used to live in `configbox_magento_xref_mprod_cbprod`, a private table with no foreign key,
 * maintained by observers. That cost a model, a resource model, a collection, a mapping service,
 * a delete observer and a copy plugin — and still lost the mapping to anything that did not go
 * through the admin: no product-API payload could carry it, a delete outside the admin orphaned
 * its row, and CSV import bypassed it entirely.
 *
 * As a product attribute it is simply product data: Magento copies it on duplicate, deletes it
 * with the product, exposes it through the product REST API and the CSV import/export, and
 * scopes it like everything else. The admin UI is unchanged — the picker stays in the
 * Customizable Options grid, where CustomOptionsPlugin puts it and ProductSave reads it back.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class AddConfigboxProductIdAttribute implements DataPatchInterface
{
    /**
     * The product attribute holding the ConfigBox product id
     */
    const ATTRIBUTE_CODE = 'configbox_product_id';

    /**
     * The table the mapping used to live in
     */
    const LEGACY_TABLE = 'configbox_magento_xref_mprod_cbprod';

    /**
     * The same table once CBX has renamed its tables. That happens in Setup\Recurring, which Magento runs
     * before the data patches: a shop that takes this patch and the renaming in one setup:upgrade (one that
     * comes from ConfigBox 3) has the rows here
     */
    const RENAMED_TABLE = 'cbx_magento_xref_mprod_cbprod';

    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @var EavSetupFactory
     */
    private $eavSetupFactory;

    /**
     * @var ProductAction
     */
    private $productAction;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup Setup object
     * @param EavSetupFactory          $eavSetupFactory EAV setup factory
     * @param ProductAction            $productAction   Product attribute writer
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        EavSetupFactory $eavSetupFactory,
        ProductAction $productAction
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->eavSetupFactory = $eavSetupFactory;
        $this->productAction = $productAction;
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $connection->startSetup();

        $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);

        $eavSetup->addAttribute(Product::ENTITY, self::ATTRIBUTE_CODE, [
            'type' => 'int',
            'label' => 'ConfigBox Product',
            'input' => 'text',
            'required' => false,
            'sort_order' => 100,
            'global' => \Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface::SCOPE_GLOBAL,
            'used_in_product_listing' => true,
            // The picker lives in the Customizable Options grid, not in the attribute form —
            // showing a second raw-id field next to it would only invite disagreement between
            // the two.
            'visible' => false,
            'user_defined' => false,
            'group' => '',
            'note' => 'Set from the ConfigBox custom option; see Rovexo_Cbx.',
        ]);

        $this->migrateLegacyMappings($connection);

        $connection->endSetup();

        return $this;
    }

    /**
     * Carry every row of the old cross-reference table onto its product.
     *
     * The table is left in place: it is created by the shared ConfigBox library's own migrations
     * (helpers/updates), so dropping it here would only have it reappear on the next library
     * upgrade. Nothing reads it after this patch.
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection Setup connection
     *
     * @return void
     */
    private function migrateLegacyMappings($connection)
    {
        $table = $this->moduleDataSetup->getTable(self::RENAMED_TABLE);

        if (!$connection->isTableExists($table)) {
            $table = $this->moduleDataSetup->getTable(self::LEGACY_TABLE);
        }

        if (!$connection->isTableExists($table)) {
            return;
        }

        $rows = $connection->fetchAll(
            $connection->select()->from($table, ['magento_product_id', 'cb_product_id'])
        );

        foreach ($rows as $row) {
            $productId = (int) $row['magento_product_id'];
            $cbProductId = (int) $row['cb_product_id'];

            if (!$productId || !$cbProductId) {
                continue;
            }

            $this->productAction->updateAttributes(
                [$productId],
                [self::ATTRIBUTE_CODE => $cbProductId],
                \Magento\Store\Model\Store::DEFAULT_STORE_ID
            );
        }
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    /**
     * Its name before the module was renamed Rovexo_Cbx (2026-12-15): a database that applied it then does
     * not apply it again.
     */
    public function getAliases()
    {
        return ['Rovexo\\Configbox\\Setup\\Patch\\Data\\AddConfigboxProductIdAttribute'];
    }
}
