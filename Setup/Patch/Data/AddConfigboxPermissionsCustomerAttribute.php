<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Customer\Model\Customer;
use Magento\Customer\Setup\CustomerSetupFactory;
use Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Rovexo\Cbx\Model\Customer\Attribute\Source\Permissions;

/**
 * The customer attribute "ConfigBox permissions" (cbx_permissions, multiselect, on the admin customer
 * form only): ConfigBox capabilities of a storefront customer, for example "Decide approvals".
 * Stored as Magento stores a multiselect - the values comma-separated in customer_entity_varchar.
 *
 * @see Permissions
 * @see cbx docs/technical/com_configbox_approvals.md, "Magento 2"
 */
class AddConfigboxPermissionsCustomerAttribute implements DataPatchInterface
{
    public const CODE = 'cbx_permissions';

    private $moduleDataSetup;

    private $customerSetupFactory;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup, CustomerSetupFactory $customerSetupFactory)
    {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->customerSetupFactory = $customerSetupFactory;
    }

    public function apply()
    {
        $setup = $this->customerSetupFactory->create(['setup' => $this->moduleDataSetup]);

        $setup->addAttribute(Customer::ENTITY, self::CODE, [
            'type' => 'varchar',
            'label' => 'ConfigBox permissions',
            'input' => 'multiselect',
            'source' => Permissions::class,
            'backend' => ArrayBackend::class,
            'required' => false,
            'visible' => true,
            'user_defined' => true,
            'system' => false,
            'position' => 200,
            'is_used_in_grid' => false,
        ]);

        $entityType = $setup->getEavConfig()->getEntityType(Customer::ENTITY);
        $attribute = $setup->getEavConfig()->getAttribute(Customer::ENTITY, self::CODE);
        $attribute->addData([
            'attribute_set_id' => (int) $entityType->getDefaultAttributeSetId(),
            'attribute_group_id' => (int) $setup->getDefaultAttributeGroupId(Customer::ENTITY, $entityType->getDefaultAttributeSetId()),
            'used_in_forms' => ['adminhtml_customer'],
        ]);
        $attribute->save();

        return $this;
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
        return ['Rovexo\\Configbox\\Setup\\Patch\\Data\\AddConfigboxPermissionsCustomerAttribute'];
    }
}
