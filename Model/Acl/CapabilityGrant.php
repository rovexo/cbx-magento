<?php

namespace Rovexo\Cbx\Model\Acl;

use Magento\Framework\Acl\Data\CacheInterface as AclDataCache;
use Magento\Framework\App\ResourceConnection;

/**
 * Gives a ConfigBox back-office capability (an ACL resource Rovexo_Cbx::<capability>) to every
 * admin role that can open ConfigBox today (it has the entry, Rovexo_Cbx::administration), so that adding the capability takes nothing away from
 * anybody. Roles with all resources need no rule; roles marked "Regional sales manager only" are left
 * out on purpose - a regional manager never edits settings.
 *
 * Used once by the data patch GrantConfigboxSettingsToRoles (the module's upgrade) and by
 * KenedoPlatformMagento2::grantBackOfficeCapabilityToManagers() (the library's migration 3.8.60).
 * Re-runnable: a role that has the rule already is not counted.
 */
class CapabilityGrant
{
    /** @var ResourceConnection */
    private $resource;

    /** @var AclDataCache */
    private $aclCache;

    public function __construct(ResourceConnection $resource, AclDataCache $aclCache)
    {
        $this->resource = $resource;
        $this->aclCache = $aclCache;
    }

    /**
     * @param string $capability e.g. 'settings'
     * @return string[] Names of the roles that got the capability now
     */
    public function grant(string $capability): array
    {
        $db = $this->resource->getConnection();
        $roles = $this->resource->getTableName('authorization_role');
        $rules = $this->resource->getTableName('authorization_rule');
        $target = 'Rovexo_Cbx::' . $capability;

        $allowed = function (string $resourceId) use ($db, $rules) {
            return $db->select()->from(['x' => $rules], ['x.role_id'])
                ->where('x.resource_id = ?', $resourceId)->where('x.permission = ?', 'allow');
        };

        $candidates = $db->fetchPairs(
            $db->select()->from(['r' => $roles], ['r.role_id', 'r.role_name'])
                ->where('r.role_type = ?', 'G')
                ->where('r.role_id IN (?)', $db->select()->from(['x' => $rules], ['x.role_id'])
                    // Only the entry opens ConfigBox: a role with the menu's node alone (Rovexo_Cbx::configbox) never could,
                    // and the update to 4.2 gives it nothing either (F05)
                    ->where('x.resource_id = ?', 'Rovexo_Cbx::administration')
                    ->where('x.permission = ?', 'allow'))
                ->where('r.role_id NOT IN (?)', $allowed('Magento_Backend::all'))
                ->where('r.role_id NOT IN (?)', $allowed('Rovexo_Cbx::regional_manager_only'))
                // A role with permissions of 4.2 was converted or made since: the rights before 4.2 mean nothing to it
                ->where('r.role_id NOT IN (?)', $db->select()->from(['x' => $rules], ['x.role_id'])
                    ->where('x.resource_id LIKE ?', 'Rovexo\\_Cbx::perm\\_%')->where('x.permission = ?', 'allow'))
                // Any row for the capability means somebody decided already: an 'allow', or a 'deny' that
                // Magento's role editor wrote when an admin left the box unticked. Neither is touched.
                ->where('r.role_id NOT IN (?)', $db->select()->from(['x' => $rules], ['x.role_id'])->where('x.resource_id = ?', $target))
        );

        foreach (array_keys($candidates) as $roleId) {
            $db->insert($rules, [
                'role_id' => (int)$roleId, 'resource_id' => $target, 'privileges' => null, 'permission' => 'allow',
            ]);
        }

        if ($candidates) {
            $this->aclCache->clean();
        }

        return array_values($candidates);
    }
}
