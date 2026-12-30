<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use ConfigboxInvitationHelper;
use KenedoPlatformMagento2StaffRights;
use KText;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\ObjectManager;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Framework\Errors\ValidationException;
use Rovexo\CbxCore\Framework\Platform\BackOfficeUsers;
use Rovexo\CbxCore\Framework\Platform\HostUsers;
use Rovexo\CbxCore\Framework\Platform\LegacyPlatform;
use Rovexo\CbxCore\Framework\Platform\StaffPerson;
use Rovexo\CbxCore\Framework\Platform\StaffRights;
use Rovexo\CbxCore\Framework\Platform\Urls;
use RuntimeException;

/**
 * CBX's permissions are ACL resources of Magento's admin roles (Rovexo_Cbx::perm_<area>_<level>), worked out by
 * KenedoPlatformMagento2StaffRights (external/kenedo/platforms/magento2/staffrights.php, where the component's tests reach it).
 * Admin users have one role each. Staff of the website are customers: they sign in to the storefront only.
 *
 * Rights are read fresh for each question that names an account.
 */
class MagentoStaffRights implements StaffRights
{
    protected ?KenedoPlatformMagento2StaffRights $rights = null;

    public function __construct(protected Urls $urls)
    {
    }

    public function holds(string $permission, int $accountId): bool
    {
        return (bool) $this->getRights()->holds($permission, $accountId);
    }

    public function isFullAdministrator(int $accountId): bool
    {
        return $this->getBackOfficeUsers()->getBackOfficeAccessLevel($accountId) === 'full';
    }

    public function mayOpenCbx(int $accountId): bool
    {
        return (bool) $this->getRights()->opensCbx($accountId);
    }

    public function hasRoles(): bool
    {
        return true;
    }

    public function listRoles(): array
    {
        return \array_values($this->getRights()->listRoles());
    }

    public function saveRole(int|string $roleId, array $permissions, string $fingerprint = ''): bool
    {
        return (bool) $this->getRights()->saveRole($roleId, $permissions, $fingerprint);
    }

    /**
     * The new admin role; 0 for a role of the website, which Magento's admin users never sign in to.
     */
    public function createRole(string $title, string $place, bool $onlyOwnPartners = false): int|string
    {
        return LegacyPlatform::toGroupId($this->getRights()->createRole($title, $place, $onlyOwnPartners));
    }

    public function mayEditRoles(): bool
    {
        return (bool) $this->getRights()->accountHasResource($this->getBackOfficeUsers()->getBackOfficeUserId(), KenedoPlatformMagento2StaffRights::EDIT_ROLES);
    }

    public function getAccountIdsWith(string $permission): array
    {
        return LegacyPlatform::toInts((array) $this->getRights()->getAccountIdsWith($permission));
    }

    public function renameRole(int|string $roleId, string $title): bool
    {
        return (bool) $this->getRights()->renameRole($roleId, $title);
    }

    public function listPeople(): array
    {
        return \array_values($this->getRights()->listPeople());
    }

    public function getPerson(int $accountId): ?StaffPerson
    {
        $person = $this->getRights()->getPerson($accountId);

        return $person instanceof StaffPerson ? $person : null;
    }

    public function mayEditPeople(): bool
    {
        return (bool) $this->getRights()->accountHasResource($this->getBackOfficeUsers()->getBackOfficeUserId(), KenedoPlatformMagento2StaffRights::EDIT_USERS);
    }

    public function setRoles(int $accountId, array $roleIds, string $fingerprint = ''): bool
    {
        return (bool) $this->getRights()->setRoles($accountId, $roleIds, $fingerprint);
    }

    public function hasOneRolePerPerson(): bool
    {
        return true;
    }

    public function combineRoles(array $roleIds, string $title): int|string
    {
        return LegacyPlatform::toGroupId($this->getRights()->combineRoles($roleIds, $title));
    }

    public function asksForPassword(): bool
    {
        return true;
    }

    public function confirmPassword(string $password): bool
    {
        return (bool) $this->getRights()->confirmPassword($password);
    }

    public function getRoleUrl(int|string $roleId): string
    {
        return $this->mayEditRoles() ? (string) $this->getBackendUrl()->getUrl('adminhtml/user_role/editrole', ['rid' => (int) $roleId]) : '';
    }

    public function getPersonUrl(int $accountId): string
    {
        return $this->mayEditPeople() ? (string) $this->getBackendUrl()->getUrl('adminhtml/user/edit', ['user_id' => $accountId]) : '';
    }

    public function mayAddPeople(int $accountId): bool
    {
        return (bool) $this->getRights()->accountHasResource($accountId, KenedoPlatformMagento2StaffRights::EDIT_USERS);
    }

    /**
     * An admin user for the back office, a customer for the website.
     */
    public function findAccount(string $email, bool $forBackOffice): int
    {
        return $forBackOffice ? (int) $this->getRights()->findAccount($email) : Cbx::get(HostUsers::class)->getPlatformUserIdByEmail($email);
    }

    /**
     * For the back office an admin user without a role; for the website a customer account, with the password given.
     */
    public function makeAccount(string $email, string $firstName, string $lastName, string $languageTag, string $password, bool $forBackOffice, int $knownId = 0): int
    {
        if ($forBackOffice) {
            return (int) $this->getRights()->makeAccount($email, $firstName, $lastName, $languageTag, $password, $knownId);
        }

        $accountId = $knownId;

        if ($accountId === 0) {
            $created = Cbx::get(HostUsers::class)->createPlatformUser(['email' => $email, 'firstname' => $firstName, 'lastname' => $lastName, 'locale' => $languageTag, 'sendHostMail' => false], 'staff invitation');

            if (empty($created['ok'])) {
                throw new RuntimeException('Magento did not make the customer account: ' . ($created['code'] ?? '') . ' ' . ($created['message'] ?? ''));
            }

            $accountId = (int) $created['platformUserId'];
        }

        $set = ConfigboxInvitationHelper::setHostPassword($accountId, $password);

        if (empty($set['ok'])) {
            throw new ValidationException('', [['field' => 'password', 'label' => '', 'message' => KText::_('INVITATION_PASSWORD_REFUSED', 'This password was not accepted. Please choose another one.')]]);
        }

        return $accountId;
    }

    /** Admin users sign in to the back office only: the website's accounts are customers. */
    public function signsInToWebsite(int $accountId): bool
    {
        return false;
    }

    /**
     * @param string $page "&controller=adminpermissions"; '' for CBX's first page
     */
    public function getBackOfficeUrl(string $page = ''): string
    {
        return $this->urls->getBackOfficeUrl('index.php?option=com_configbox' . $page);
    }

    public function mayChangeAccount(int $accountId, int $otherAccountId): bool
    {
        return (bool) $this->getRights()->mayChangeAccount($accountId, $otherAccountId);
    }

    public function convertFromBefore(bool $managersDecideRequests, bool $managersReleasePrices, bool $sellsWithCommerce): array
    {
        $given = [];

        foreach ((array) $this->getRights()->convertFromBefore($managersDecideRequests, $managersReleasePrices) as $title => $permissions) {
            $given[(string) $title] = LegacyPlatform::toStrings((array) $permissions);
        }

        return $given;
    }

    /**
     * The one object that knows Magento's roles. The old platform class hands its own questions to the same one.
     */
    public function getRights(): KenedoPlatformMagento2StaffRights
    {
        if ($this->rights === null) {
            require_once \dirname((new \ReflectionClass(\KenedoPlatformMagento2::class))->getFileName()) . '/staffrights.php';
            $this->rights = new KenedoPlatformMagento2StaffRights();
        }

        return $this->rights;
    }

    protected function getBackOfficeUsers(): BackOfficeUsers
    {
        return Cbx::get(BackOfficeUsers::class);
    }

    protected function getBackendUrl(): BackendUrl
    {
        return ObjectManager::getInstance()->get(BackendUrl::class);
    }
}
