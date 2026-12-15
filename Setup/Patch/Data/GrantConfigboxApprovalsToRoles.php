<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Framework\Setup\Patch\DataPatchInterface;
use Rovexo\Cbx\Model\Acl\CapabilityGrant;

/**
 * Gives "Decide approvals" (Rovexo_Cbx::approvals) once to every admin role that can open ConfigBox,
 * regional-manager roles and roles with a rule for it left out - so the back office's approvals keep the
 * people who decided account requests before the permission existed.
 */
class GrantConfigboxApprovalsToRoles implements DataPatchInterface
{
    private $grant;

    public function __construct(CapabilityGrant $grant)
    {
        $this->grant = $grant;
    }

    public function apply()
    {
        $this->grant->grant('approvals');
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
        return ['Rovexo\\Configbox\\Setup\\Patch\\Data\\GrantConfigboxApprovalsToRoles'];
    }
}
