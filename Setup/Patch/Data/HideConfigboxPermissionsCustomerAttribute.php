<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Since CBX 4.2 a customer on Magento has no right in ConfigBox (the staff decides and prices as admin users): the customer
 * attribute "ConfigBox permissions" leaves the customer form and the customer's own forms, and is no longer shown anywhere.
 * Its values stay where they are, in customer_entity_varchar: ConfigBox's update 3.8.961 reads them once, also when it runs
 * after setup:upgrade, to name on the dashboard the customers who had a right. A store without the attribute is left alone.
 *
 * @see AddConfigboxPermissionsCustomerAttribute
 */
class HideConfigboxPermissionsCustomerAttribute implements DataPatchInterface
{
    /** @var ModuleDataSetupInterface */
    protected $moduleDataSetup;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup)
    {
        $this->moduleDataSetup = $moduleDataSetup;
    }

    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $attributeId = (int) $connection->fetchOne(
            $connection->select()
                ->from(['a' => $this->moduleDataSetup->getTable('eav_attribute')], ['attribute_id'])
                ->join(['t' => $this->moduleDataSetup->getTable('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
                ->where('t.entity_type_code = ?', 'customer')
                ->where('a.attribute_code = ?', AddConfigboxPermissionsCustomerAttribute::CODE)
        );

        if ($attributeId === 0) {
            return $this;
        }

        $connection->delete($this->moduleDataSetup->getTable('customer_form_attribute'), ['attribute_id = ?' => $attributeId]);
        $connection->update(
            $this->moduleDataSetup->getTable('customer_eav_attribute'),
            ['is_visible' => 0, 'is_used_in_grid' => 0, 'is_visible_in_grid' => 0, 'is_filterable_in_grid' => 0, 'is_searchable_in_grid' => 0],
            ['attribute_id = ?' => $attributeId]
        );

        return $this;
    }

    public static function getDependencies()
    {
        return [AddConfigboxPermissionsCustomerAttribute::class];
    }

    public function getAliases()
    {
        return [];
    }
}
