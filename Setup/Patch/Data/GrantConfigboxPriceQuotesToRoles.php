<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Framework\Setup\Patch\DataPatchInterface;
use Rovexo\Cbx\Model\Acl\CapabilityGrant;

/**
 * Gives "Price quotes" (Rovexo_Cbx::price_quotes) once to every admin role that can open ConfigBox,
 * regional-manager roles and roles with a rule for it left out - so the people who
 * released the prices of quotes before the permission existed still can.
 */
class GrantConfigboxPriceQuotesToRoles implements DataPatchInterface
{
    private $grant;

    public function __construct(CapabilityGrant $grant)
    {
        $this->grant = $grant;
    }

    public function apply()
    {
        $this->grant->grant('price_quotes');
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
        return ['Rovexo\\Configbox\\Setup\\Patch\\Data\\GrantConfigboxPriceQuotesToRoles'];
    }
}
