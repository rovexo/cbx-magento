<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Framework\Setup\Patch\DataPatchInterface;
use Rovexo\Cbx\Model\Acl\CapabilityGrant;

/**
 * The ACL resource Rovexo_Cbx::settings ("Edit ConfigBox settings") is new: without this patch
 * every admin role that could edit ConfigBox's settings before would lose them on upgrade. Gives it to
 * each role that can open ConfigBox, except regional-manager roles (cbx docs/technical/
 * com_configbox_backoffice_permissions.md). The library's migration 3.8.60 asks for the same through
 * KenedoPlatformMagento2::grantBackOfficeCapabilityToManagers(); on a store that ran 3.8.60 before the
 * platform method was mapped, this patch is what does it.
 */
class GrantConfigboxSettingsToRoles implements DataPatchInterface
{
    /** @var CapabilityGrant */
    private $grant;

    public function __construct(CapabilityGrant $grant)
    {
        $this->grant = $grant;
    }

    public function apply()
    {
        $this->grant->grant('settings');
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
        return ['Rovexo\\Configbox\\Setup\\Patch\\Data\\GrantConfigboxSettingsToRoles'];
    }
}
