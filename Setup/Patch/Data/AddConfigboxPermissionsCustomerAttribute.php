<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Customer\Setup\CustomerSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * The customer attribute "ConfigBox permissions" (cbx_permissions, multiselect, on the admin customer
 * form only): ConfigBox capabilities of a storefront customer, for example "Decide approvals".
 * Stored as Magento stores a multiselect - the values comma-separated in customer_entity_varchar.
 *
 * Since CBX 4.2 a customer on Magento has no right in ConfigBox: the staff decides and prices as admin users,
 * also on the website (the staff sign-in). So the patch makes the attribute no more: a new store never has it.
 * A store that had it keeps it hidden, with its values (HideConfigboxPermissionsCustomerAttribute), because
 * ConfigBox's update 3.8.961 reads them once to name on the dashboard who had a right.
 *
 * @see \Rovexo\Cbx\Model\Customer\Attribute\Source\Permissions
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
        // Nothing: see the class comment. Kept, so that a store that applied it does not see a patch go missing.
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
