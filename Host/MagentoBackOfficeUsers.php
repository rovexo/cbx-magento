<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KenedoPlatform;
use KLog;
use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\AuthorizationInterface;
use Rovexo\Cbx\Model\Acl\CapabilityGrant;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Framework\Platform\BackOfficeUsers;
use Rovexo\CbxCore\Framework\Platform\HostUsers;
use Rovexo\CbxCore\Framework\Platform\LegacyPlatform;
use Rovexo\CbxCore\Framework\Platform\StaffRights;
use Rovexo\CbxCore\Framework\Platform\Urls;
use stdClass;
use Throwable;

/**
 * The back office on Magento is the ADMIN user store (Magento\Backend\Model\Auth\Session, table admin_user), never the customer
 * HostUsers::getUserId() answers with. Admin users and customers are separate accounts with ids of their own.
 *
 * A back-office capability is the module's ACL resource Rovexo_Cbx::<capability> (etc/acl.xml), read from the admin user's role; a
 * role with all resources (Magento_Backend::all) always passes. The access level: Magento_Backend::all is `full`, the resource
 * Rovexo_Cbx::regional_manager_only ("Regional sales manager only") `regional_manager`, anything else `standard`.
 *
 * @see docs/technical/com_configbox_regional_manager_scope.md, docs/technical/com_configbox_permissions.md
 */
class MagentoBackOfficeUsers implements BackOfficeUsers
{
    protected ?int $permissionsAttributeId = null;

    public function __construct(protected Urls $urls, protected StaffRights $staffRights)
    {
    }

    public function getBackOfficeUserId(): int
    {
        // The admin user a storefront request acts as (HostUsers::actAsUser(), the product builder)
        $acting = $this->getActingUserId();

        if ($acting !== 0) {
            return $acting;
        }

        try {
            $auth = ObjectManager::getInstance()->get(AdminSession::class);

            if ($auth->isLoggedIn() && $auth->getUser()) {
                return (int) $auth->getUser()->getId();
            }
        } catch (Throwable) {
            // No admin area in this request (storefront, console): nobody is signed in to the back office
        }

        return 0;
    }

    /**
     * Active admin users whose role reaches CBX: all resources, or CBX's own.
     */
    public function getBackOfficeUsers(): array
    {
        $db = KenedoPlatform::getDb();
        $db->setQuery("SELECT DISTINCT u.`user_id` AS `id`, TRIM(CONCAT(u.`firstname`, ' ', u.`lastname`)) AS `name`, u.`username`, u.`email`
            FROM `admin_user` AS u
            JOIN `authorization_role` AS ur ON ur.`user_id` = u.`user_id` AND ur.`role_type` = 'U' AND ur.`user_type` = '2'
            JOIN `authorization_rule` AS r ON r.`role_id` = ur.`parent_id` AND r.`permission` = 'allow'
                AND r.`resource_id` IN ('Magento_Backend::all', 'Rovexo_Cbx::configbox', 'Rovexo_Cbx::administration')
            WHERE u.`is_active` = 1
            ORDER BY `name`, u.`username`");

        return $this->withIntIds(LegacyPlatform::toObjects($db->loadObjectList() ?: []));
    }

    /**
     * One admin user, whatever their role and whether active or not.
     */
    public function getBackOfficeUserContact(int $backOfficeUserId): ?array
    {
        $db = KenedoPlatform::getDb();
        $db->setPreparedQuery('SELECT `user_id`, `firstname`, `lastname`, `username`, `email`, `is_active`, `interface_locale` FROM `admin_user` WHERE `user_id` = :id', ['id' => $backOfficeUserId]);
        $row = $db->loadObject();

        if (!$row) {
            return null;
        }

        return LegacyPlatform::toRecord([
            'id' => (int) $row->user_id,
            'name' => \trim($row->firstname . ' ' . $row->lastname),
            'username' => (string) $row->username,
            'email' => (string) $row->email,
            'language' => \str_replace('_', '-', (string) $row->interface_locale),
            'blocked' => ((int) $row->is_active !== 1),
        ]);
    }

    /**
     * No: admin users (admin_user) and customers (customer_entity) have ids of their own, so a customer id is never looked up
     * among getBackOfficeUsers().
     */
    public function backOfficeUsersAreStorefrontAccounts(): bool
    {
        return false;
    }

    public function getBackOfficeAccessLevel(int $backOfficeUserId): string
    {
        if ($backOfficeUserId === 0) {
            return 'standard';
        }

        // Magento keeps the role of an admin user who may no longer sign in: they have no access level of their own
        $db = KenedoPlatform::getDb();
        $db->setQuery('SELECT `is_active` FROM `admin_user` WHERE `user_id` = ' . $backOfficeUserId);

        if ((int) $db->loadResult() !== 1) {
            return 'standard';
        }

        $db->setQuery("SELECT r.`resource_id`
            FROM `authorization_role` AS ur
            JOIN `authorization_rule` AS r ON r.`role_id` = ur.`parent_id` AND r.`permission` = 'allow'
            WHERE ur.`user_id` = " . $backOfficeUserId . " AND ur.`role_type` = 'U' AND ur.`user_type` = '2'
                AND r.`resource_id` IN ('Magento_Backend::all', 'Rovexo_Cbx::regional_manager_only')");
        $resources = $db->loadResultList() ?: [];

        if (\in_array('Magento_Backend::all', $resources, true)) {
            return 'full';
        }

        return \in_array('Rovexo_Cbx::regional_manager_only', $resources, true) ? 'regional_manager' : 'standard';
    }

    /**
     * In the admin area everybody who got there may (Magento's ACL let them in). On the storefront nobody may, but the admin user
     * a request acts as (the product builder). An account named by its id is an admin user, in the back office or not: an app's
     * token exchange and a key's reminder run outside it. Customers never open CBX's back office.
     */
    public function isAuthorized(string $task, ?int $userId = null, ?int $minGroupId = null): bool
    {
        if ($userId !== null && !($this->urls->isAdminArea() && $userId === $this->getBackOfficeUserId())) {
            return $this->staffRights->mayOpenCbx($userId);
        }

        if ($this->urls->isAdminArea()) {
            return true;
        }

        $acting = $this->getActingUserId();

        if ($acting !== 0 && ($userId === null || $userId === $acting)) {
            return $this->canBackOfficeUser('configbox', $acting);
        }

        return false;
    }

    /**
     * No admin user (0) never passes; the console is let through before the platform is asked (ConfigboxBackOfficePermissions::can()).
     */
    public function canBackOfficeUser(string $capability, ?int $backOfficeUserId = null): bool
    {
        $userId = $backOfficeUserId ?? $this->getBackOfficeUserId();

        if ($userId === 0 || \preg_match('/^[a-z_]+$/', $capability) !== 1) {
            return false;
        }

        $db = KenedoPlatform::getDb();
        $db->setPreparedQuery("SELECT r.`resource_id`
            FROM `authorization_role` AS ur
            JOIN `authorization_rule` AS r ON r.`role_id` = ur.`parent_id` AND r.`permission` = 'allow'
            WHERE ur.`user_id` = :uid AND ur.`role_type` = 'U' AND ur.`user_type` = '2'
                AND r.`resource_id` IN ('Magento_Backend::all', :resource)", ['uid' => $userId, 'resource' => 'Rovexo_Cbx::' . $capability]);

        return (bool) ($db->loadResultList() ?: []);
    }

    /**
     * Never: only admin users have rights (StaffRights::holds()).
     */
    public function canPlatformUser(string $capability, ?int $platformUserId = null): bool
    {
        return false;
    }

    /**
     * The active customers whose attribute cbx_permissions held the capability before 4.2: id, name, email.
     */
    public function getPlatformUsersWithCapability(string $capability): array
    {
        $attributeId = $this->getPermissionsAttributeId();

        if ($attributeId === 0 || \preg_match('/^[a-z_]+$/', $capability) !== 1) {
            return [];
        }

        $db = KenedoPlatform::getDb();
        $db->setPreparedQuery("SELECT c.`entity_id` AS `id`, TRIM(CONCAT(c.`firstname`, ' ', c.`lastname`)) AS `name`, c.`email`
            FROM `customer_entity_varchar` AS v
            JOIN `customer_entity` AS c ON c.`entity_id` = v.`entity_id` AND c.`is_active` = 1
            WHERE v.`attribute_id` = :attr AND FIND_IN_SET(:cap, v.`value`)
            ORDER BY `name`, c.`email`", ['attr' => $attributeId, 'cap' => $capability]);

        return $this->withIntIds(LegacyPlatform::toObjects($db->loadObjectList() ?: []));
    }

    /**
     * Whether anybody but the all-resources roles holds it: an admin role through the resource Rovexo_Cbx::<capability>.
     */
    public function isCapabilityGrantedToAnyGroup(string $capability): ?bool
    {
        if (\preg_match('/^[a-z_]+$/', $capability) !== 1) {
            return false;
        }

        $db = KenedoPlatform::getDb();
        $db->setPreparedQuery("SELECT COUNT(*) FROM `authorization_rule` WHERE `permission` = 'allow' AND `resource_id` = :resource", ['resource' => 'Rovexo_Cbx::' . $capability]);

        return (int) $db->loadResult() > 0;
    }

    /**
     * Every admin role that can open CBX today gets the capability, except regional-manager roles and roles that have a rule for it
     * already (Model\Acl\CapabilityGrant; the data patch GrantConfigboxSettingsToRoles does the same once on upgrade).
     */
    public function grantBackOfficeCapabilityToManagers(string $capability): array
    {
        try {
            return LegacyPlatform::toStrings((array) ObjectManager::getInstance()->get(CapabilityGrant::class)->grant($capability));
        } catch (Throwable $e) {
            KLog::log('Could not give the back-office capability "' . $capability . '" to the admin roles: ' . $e->getMessage(), 'error');

            return [];
        }
    }

    /**
     * Magento's roles get CBX's rights in its role editor and through grantBackOfficeCapabilityToManagers(): nothing to seed.
     */
    public function seedCapability(string $capability, array $groupIds = []): array
    {
        return [];
    }

    public function platformUserIsSuperUser(int $platformUserId): bool
    {
        return false;
    }

    /**
     * Never: a Magento customer is not an admin user (a separate user store).
     */
    public function isPlatformBackOfficeUser(int $platformUserId): ?bool
    {
        return false;
    }

    /**
     * Whether the signed-in admin may open Magento's customer form, asked of Magento's authorization.
     */
    public function userCanEditPlatformUsers(): bool
    {
        if (!$this->urls->isAdminArea()) {
            return false;
        }

        try {
            return (bool) ObjectManager::getInstance()->get(AuthorizationInterface::class)->isAllowed('Magento_Customer::manage');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * CBX's users are Magento customers (platform_user_id = customer entity id), and the admin's customer form is reachable from the
     * admin area: the order view can link to it.
     */
    public function platformUserEditFormIsReachable(): bool
    {
        return $this->urls->isAdminArea();
    }

    /**
     * The admin user this request acts as: HostUsers::actAsUser(), kept by MagentoHostUsers.
     */
    protected function getActingUserId(): int
    {
        $users = Cbx::get(HostUsers::class);

        return ($users instanceof MagentoHostUsers) ? $users->getActingUserId() : 0;
    }

    protected function getPermissionsAttributeId(): int
    {
        if ($this->permissionsAttributeId === null) {
            $db = KenedoPlatform::getDb();
            $db->setQuery("SELECT a.`attribute_id` FROM `eav_attribute` AS a
                JOIN `eav_entity_type` AS t ON t.`entity_type_id` = a.`entity_type_id` AND t.`entity_type_code` = 'customer'
                WHERE a.`attribute_code` = 'cbx_permissions'");
            $this->permissionsAttributeId = (int) $db->loadResult();
        }

        return $this->permissionsAttributeId;
    }

    /**
     * @param list<object> $users
     * @return list<object>
     */
    protected function withIntIds(array $users): array
    {
        foreach ($users as $user) {
            if ($user instanceof stdClass && isset($user->id)) {
                $user->id = (int) $user->id;
            }
        }

        return $users;
    }
}
