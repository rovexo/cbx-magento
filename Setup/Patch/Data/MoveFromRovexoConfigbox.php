<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * The module was called Rovexo_Configbox (namespace Rovexo\Configbox) until 2026-12-15. A database that ran
 * it holds the old names where Magento stores them, and this patch moves them over:
 *
 * - authorization_rule.resource_id: the ACL resources Rovexo_Configbox::* become Rovexo_Cbx::*. Without
 *   this every admin role that is not "all resources" silently loses CBX.
 * - eav_attribute.source_model (and its note): the customer attribute cbx_permissions names
 *   Rovexo\Configbox\Model\Customer\Attribute\Source\Permissions.
 * - setup_module: the rows of Rovexo_Configbox and Rovexo_ConfigboxCustomizations, modules that no longer
 *   exist.
 *
 * The data patches themselves carry their old class names in getAliases(), so they are not applied twice.
 * Names Magento does not store (the route `configbox`, the option type `configbox`, the product attribute
 * configbox_product_id) did not change. A fresh install finds nothing to move.
 */
class MoveFromRovexoConfigbox implements DataPatchInterface
{
    /** @var ModuleDataSetupInterface */
    private $setup;

    public function __construct(ModuleDataSetupInterface $setup)
    {
        $this->setup = $setup;
    }

    public function apply()
    {
        $connection = $this->setup->getConnection();
        $connection->startSetup();

        // ACL rules. A role could hold a rule under both names (granted again after the rename): the new
        // one wins, the old one goes.
        $rules = $this->setup->getTable('authorization_rule');
        $connection->query(
            "UPDATE IGNORE `{$rules}` SET `resource_id` = CONCAT('Rovexo_Cbx::', SUBSTRING(`resource_id`, "
            . (strlen('Rovexo_Configbox::') + 1) . ")) WHERE `resource_id` LIKE 'Rovexo\\_Configbox::%'"
        );
        $connection->delete($rules, ["resource_id LIKE 'Rovexo\\\\_Configbox::%'"]);

        $attributes = $this->setup->getTable('eav_attribute');
        foreach (['source_model', 'backend_model', 'frontend_model', 'note'] as $column) {
            $connection->query(
                "UPDATE `{$attributes}` SET `{$column}` = REPLACE(REPLACE(`{$column}`, 'Rovexo\\\\Configbox\\\\', 'Rovexo\\\\Cbx\\\\'), 'Rovexo_Configbox', 'Rovexo_Cbx')"
                . " WHERE `{$column}` LIKE '%Rovexo%Configbox%'"
            );
        }

        $connection->delete(
            $this->setup->getTable('setup_module'),
            ['module IN (?)' => ['Rovexo_Configbox', 'Rovexo_ConfigboxCustomizations']]
        );

        $connection->endSetup();
        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
