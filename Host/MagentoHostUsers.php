<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KenedoPlatform;
use KenedoPlatformMagento2;
use KLog;
use KSession;
use KText;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\AuthenticationInterface;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\State\InputMismatchException;
use Magento\Framework\Session\Config\ConfigInterface as SessionConfig;
use Magento\Framework\Stdlib\Cookie\CookieMetadata;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PhpCookieManager;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Rovexo\Cbx\Model\FormKeyCookie;
use Rovexo\Cbx\Model\SilentAccount;
use Rovexo\Cbx\Plugin\Customer\WithoutWelcomeMail;
use Rovexo\CbxCore\Framework\Platform\HostSettings;
use Rovexo\CbxCore\Framework\Platform\HostUsers;
use Rovexo\CbxCore\Framework\Platform\LegacyPlatform;
use Rovexo\CbxCore\Framework\Platform\Urls;
use stdClass;
use Throwable;

/**
 * The storefront's accounts are Magento's customers (customer_entity; the e-mail address is the user name). Passwords, their rules,
 * the lock after wrong passwords and the welcome mails are Magento's own (AccountManagement).
 *
 * A request may act as an admin user who is not signed in here (the product builder on the storefront, and staff who signed in on
 * the website): BackOfficeUsers answers for them, and with workAsBackOfficeUser() the customer of the browser is nobody meanwhile.
 * Nothing of it reaches a session.
 */
class MagentoHostUsers implements HostUsers
{
    protected int $actingUserId = 0;

    protected bool $hidesCustomer = false;

    /** @var list<string> */
    protected array $errors = [];

    public function __construct(protected HostSettings $settings, protected Urls $urls)
    {
    }

    public function isLoggedIn(): bool
    {
        if ($this->hidesCustomer) {
            return false;
        }

        try {
            return (bool) $this->get(CustomerSession::class)->isLoggedIn();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The signed-in customer, 0 for a guest - and 0 in the admin area, where the customer session holds nobody.
     */
    public function getUserId(): int
    {
        if ($this->hidesCustomer) {
            return 0;
        }

        try {
            return (int) $this->get(CustomerSession::class)->getCustomerId();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * The customer's e-mail address, which is the user name everywhere on Magento.
     */
    public function getUserName(?int $userId = null): string
    {
        $userId ??= $this->getUserId();

        if ($userId <= 0) {
            return '';
        }

        try {
            return (string) $this->get(CustomerRepositoryInterface::class)->getById($userId)->getEmail();
        } catch (Throwable) {
            return '';
        }
    }

    public function getUserFullName(?int $userId = null): string
    {
        $profile = $this->getUserProfile($userId);

        return \trim($profile['first_name'] . ' ' . $profile['last_name']);
    }

    /**
     * First and last name as Magento keeps them, apart: joined and split again, every "van der Berg" would come out wrong.
     *
     * @return array{first_name: string, last_name: string, email: string} Empty strings for a guest or an unknown id
     */
    public function getUserProfile(?int $userId = null): ?array
    {
        $profile = ['first_name' => '', 'last_name' => '', 'email' => ''];
        $userId ??= $this->getUserId();

        if ($userId <= 0) {
            return $profile;
        }

        try {
            $customer = $this->get(CustomerRepositoryInterface::class)->getById($userId);
            $profile = ['first_name' => (string) $customer->getFirstname(), 'last_name' => (string) $customer->getLastname(), 'email' => (string) $customer->getEmail()];
        } catch (Throwable) {
            // NoSuchEntityException for an id nobody has: a normal answer
        }

        return $profile;
    }

    /**
     * The stored hash of the customer's password; CBX tells from it whether one was set.
     */
    public function getUserPasswordEncoded(?int $userId = null): string
    {
        $userId ??= $this->getUserId();

        if ($userId <= 0) {
            return '';
        }

        $db = KenedoPlatform::getDb();
        $db->setQuery('SELECT `password_hash` FROM `customer_entity` WHERE `entity_id` = ' . $userId);

        return (string) $db->loadResult();
    }

    /**
     * @param string $username The customer's e-mail address
     * @return int 0 when no customer has it
     */
    public function getUserIdByUsername(string $username): int
    {
        if (\trim($username) === '') {
            return 0;
        }

        try {
            return (int) $this->get(CustomerRepositoryInterface::class)->get($username)->getId();
        } catch (Throwable) {
            return 0;
        }
    }

    public function getPlatformUserIdByEmail(string $email): int
    {
        return $this->getUserIdByUsername($email);
    }

    /**
     * id, name, email, username, language ('' - the store view decides), blocked.
     */
    public function getPlatformUserContact(int $platformUserId): ?array
    {
        if ($platformUserId === 0) {
            return null;
        }

        $db = KenedoPlatform::getDb();
        $db->setQuery('SELECT `entity_id`, `firstname`, `lastname`, `email`, `is_active` FROM `customer_entity` WHERE `entity_id` = ' . $platformUserId);
        $row = $db->loadObject();

        if (!$row) {
            return null;
        }

        return LegacyPlatform::toRecord([
            'id' => (int) $row->entity_id,
            'name' => \trim($row->firstname . ' ' . $row->lastname),
            'username' => (string) $row->email,
            'email' => (string) $row->email,
            'language' => '',
            'blocked' => ((int) $row->is_active !== 1),
        ]);
    }

    /**
     * When the account was made; the last visit is Magento's customer log, not read here.
     */
    public function getPlatformUserDates(int $platformUserId): ?array
    {
        if ($platformUserId === 0) {
            return null;
        }

        $db = KenedoPlatform::getDb();
        $db->setQuery('SELECT `created_at` FROM `customer_entity` WHERE `entity_id` = ' . $platformUserId);
        $created = $db->loadResult();

        return ($created === null) ? null : ['registered' => (string) $created, 'lastVisit' => '', 'lastVisitKnown' => false];
    }

    public function getUserLastSignIn(int $userId): string
    {
        return '';
    }

    /**
     * Active customers whose name or e-mail address contains the term, by name: id, name, email.
     */
    public function searchPlatformUsers(string $term, int $limit = 30): array
    {
        $term = \trim($term);
        $where = '';
        $params = [];

        if ($term !== '') {
            $like = '%' . \addcslashes($term, '%_\\') . '%';
            $where = " AND (CONCAT(`firstname`, ' ', `lastname`) LIKE :name OR `email` LIKE :email)";
            $params = ['name' => $like, 'email' => $like];
        }

        $db = KenedoPlatform::getDb();
        $db->setPreparedQuery("SELECT `entity_id` AS `id`, TRIM(CONCAT(`firstname`, ' ', `lastname`)) AS `name`, `email`
            FROM `customer_entity`
            WHERE `is_active` = 1" . $where . '
            ORDER BY `name`, `email` LIMIT ' . \max(1, $limit), $params);

        $users = LegacyPlatform::toObjects($db->loadObjectList() ?: []);

        foreach ($users as $user) {
            $user->id = (int) $user->id;
        }

        return $users;
    }

    public function listPlatformUserIds(): ?array
    {
        return null;
    }

    /**
     * The store's zone (general/locale/timezone): Magento's customers and admin users have none of their own.
     */
    public function getUserTimezoneName(?int $userId = null): string
    {
        return $this->settings->getSiteTimezoneName();
    }

    public function getUserOwnTimezoneName(?int $userId = null): string
    {
        return '';
    }

    /**
     * The customer's store view becomes the one of their website in that language (the same locale, else the same language).
     *
     * @return bool|null true changed, false already so, null no such store view or the customer cannot be changed
     */
    public function setUserLanguage(int $userId, string $languageTag): ?bool
    {
        $languageTag = \str_replace('_', '-', \trim($languageTag));

        if ($userId <= 0 || $languageTag === '') {
            return null;
        }

        try {
            $repository = $this->get(CustomerRepositoryInterface::class);
            $customer = $repository->getById($userId);
            $config = $this->get(ScopeConfigInterface::class);
            $exact = null;
            $sameLanguage = null;

            foreach ($this->get(StoreManagerInterface::class)->getWebsite((int) $customer->getWebsiteId())->getStores() as $store) {
                $locale = \str_replace('_', '-', (string) $config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store->getId()));

                if ($locale === $languageTag && $exact === null) {
                    $exact = (int) $store->getId();
                }

                if (\strtok($locale, '-') === \strtok($languageTag, '-') && $sameLanguage === null) {
                    $sameLanguage = (int) $store->getId();
                }
            }

            $storeId = $exact ?? $sameLanguage;

            if ($storeId === null) {
                return null;
            }

            if ((int) $customer->getStoreId() === $storeId) {
                return false;
            }

            $customer->setStoreId($storeId);
            $repository->save($customer);

            return true;
        } catch (Throwable $e) {
            KLog::log('Could not set the store view of Magento customer ' . $userId . ' to language ' . $languageTag . ': ' . $e->getMessage(), 'warning');

            return null;
        }
    }

    /**
     * Checks a customer's password with Magento's AccountManagement (its hashing, the rehash on sign-in and its lock after wrong
     * passwords), and changes no session: that is login()'s. Whatever throws inside (observers of customer_customer_authenticated)
     * reads as "not authenticated", never as a 500.
     *
     * The module's second-step guard (Plugin\Customer\SecondSignInStep) lets this check through while
     * KenedoPlatformMagento2::$checkingPasswordForConfigbox is set: CBX's own sign-in asks for the second step itself.
     */
    public function authenticate(string $username, string $passwordClear, string $secretKey = ''): bool
    {
        if (\trim($username) === '' || $passwordClear === '') {
            return false;
        }

        KenedoPlatformMagento2::$checkingPasswordForConfigbox = true;

        try {
            $this->get(AccountManagementInterface::class)->authenticate($username, $passwordClear);

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            KenedoPlatformMagento2::$checkingPasswordForConfigbox = false;
        }
    }

    public function authenticateAccount(int $platformUserId, string $passwordClear, string $secretKey = ''): ?bool
    {
        return null;
    }

    /**
     * Signs the customer into the storefront session; authenticate() came first. The session id is new afterwards, as after Magento's
     * own LoginPost: an id planted before the sign-in is no use after it.
     */
    public function login(string $username, bool $remember = false): bool
    {
        if (\trim($username) === '') {
            return false;
        }

        try {
            $customer = $this->get(CustomerRepositoryInterface::class)->get($username);
            $session = $this->get(CustomerSession::class);
            $session->setCustomerDataAsLoggedIn($customer);
            $session->regenerateId();
            $this->dropPrivateContentCookie();
            $this->dropPageCacheContext(true);
            // Magento threw the form key away at the sign-in. The page that stays open gets the new one (configbox/m2, on cbLogin),
            // and the next one must not invent another.
            $this->get(FormKeyCookie::class)->share();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function supportsRememberedLogin(): bool
    {
        return false;
    }

    /**
     * As Magento's own customer/account/logout: the customer session ends, and the cookie mage-cache-sessid goes (without that the
     * header's "Welcome, <name>" stays from the browser's storage). CBX's own user of the session goes too.
     */
    public function logout(): bool
    {
        $session = $this->get(CustomerSession::class);

        if ($session->isLoggedIn()) {
            $lastCustomerId = $session->getId();
            $session->logout()->setLastCustomerId($lastCustomerId);
        }

        KSession::delete('user_id', 'com_configbox');

        $this->dropPrivateContentCookie();
        $this->dropPageCacheContext(false);

        return true;
    }

    public function canActAsUser(): bool
    {
        return true;
    }

    /**
     * The rest of this request works as an admin user who is not signed in here (ConfigboxBuilderSession::actAsAdministrator(), which
     * has checked that the request may). getUserId() stays the storefront customer, whose ids are another user store.
     *
     * @param int $userId admin_user.user_id, 0 to stop
     */
    public function actAsUser(int $userId): void
    {
        $this->actingUserId = \max(0, $userId);
    }

    /**
     * As actAsUser(), for staff who signed in on the website (Access\Website\StaffSignIn): the customer who may be signed in on the
     * same browser is nobody until this is called with 0.
     */
    public function workAsBackOfficeUser(int $userId): void
    {
        $this->actAsUser($userId);
        $this->hidesCustomer = ($this->actingUserId !== 0);
    }

    /**
     * @return int The admin user this request acts as, 0 for none
     */
    public function getActingUserId(): int
    {
        return $this->actingUserId;
    }

    /**
     * A customer with the password the person chose: Magento's own registration (its password rules, its welcome mail), in the store
     * view of the request. ConfigBox's forms "Request a company account" and "Become a sales partner" make accounts so.
     *
     * @param object $data email, username, name, password; silentAccount for one made on the way (no password, CBX's mail)
     * @param list<int> $groupIds Magento customer group ids; the first one is used
     * @return object|null id, name, username (the e-mail), password (the stored hash)
     */
    public function registerUser(object $data, array $groupIds = []): ?object
    {
        $this->errors = [];
        $email = \trim((string) ($data->email ?? ''));

        if ($email === '' || \filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->errors[] = KText::_('Please enter a valid e-mail address.');

            return null;
        }

        $parts = \preg_split('/\s+/', \trim((string) ($data->name ?? '')), 2) ?: [];
        $firstName = (($parts[0] ?? '') !== '') ? $parts[0] : $email;
        $lastName = (($parts[1] ?? '') !== '') ? $parts[1] : $firstName;

        try {
            $store = $this->get(StoreManagerInterface::class)->getStore();
            $customer = $this->get(CustomerInterfaceFactory::class)->create();
            $customer->setEmail($email);
            $customer->setFirstname($firstName);
            $customer->setLastname($lastName);
            $customer->setStoreId((int) $store->getId());
            $customer->setWebsiteId((int) $store->getWebsiteId());

            $groupIds = \array_values(\array_filter(\array_map('intval', $groupIds)));

            if ($groupIds !== []) {
                $customer->setGroupId($groupIds[0]);
            }

            $accounts = $this->get(AccountManagementInterface::class);

            if (!empty($data->silentAccount)) {
                // Made on the way (ConfigboxGuestAccount): no password, and ConfigBox's mail instead of Magento's. The only way in is a
                // link mailed to the address, so Magento need not have it confirmed once more.
                $created = WithoutWelcomeMail::during(static fn () => $accounts->createAccount($customer, null));
                $this->get(SilentAccount::class)->confirm((int) $created->getId());
            } else {
                $created = $accounts->createAccount($customer, (string) ($data->password ?? ''));
            }

            $user = new stdClass();
            $user->id = (int) $created->getId();
            $user->name = \trim($firstName . ' ' . $lastName);
            $user->username = $email;
            $user->password = (string) $this->get(CustomerRegistry::class)->retrieveSecureData((int) $created->getId())->getPasswordHash();

            return $user;
        } catch (InputMismatchException) {
            $this->errors[] = KText::_('An account with this e-mail address exists already. Please sign in.');
        } catch (InputException $e) {
            // Magento's password rules (length, character classes) speak for themselves
            $this->errors[] = $e->getMessage();
        } catch (Throwable $e) {
            KLog::log('Magento refused to create the customer account: ' . $e->getMessage(), 'error');
            $this->errors[] = KText::_('Your account could not be created just now. Please try again in a moment.');
        }

        return null;
    }

    /**
     * A customer made with no password: Magento stores no hash, issues a reset token and sends its registered_no_password welcome
     * mail with the link to set one. It signs nobody in. The store view: $data['storeId'], else the first whose locale is
     * $data['locale'], else the default one; the mail is made in that store's frontend, which is what makes it work from the console.
     */
    public function createPlatformUser(array $data, string $context): array
    {
        $result = ['ok' => false, 'platformUserId' => 0, 'username' => '', 'passwordSetByHost' => false, 'code' => null, 'message' => ''];
        $email = \trim((string) ($data['email'] ?? ''));

        if ($email === '' || \filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['code' => 'email_invalid', 'message' => 'That is not a valid e-mail address.'] + $result;
        }

        $existingId = $this->getUserIdByUsername($email);

        if ($existingId !== 0) {
            return ['code' => 'email_taken', 'platformUserId' => $existingId, 'username' => $email, 'message' => 'An account with that e-mail address exists already.'] + $result;
        }

        $emulation = null;

        try {
            $storeId = $this->getStoreForNewCustomer($data);
            $store = $this->get(StoreManagerInterface::class)->getStore($storeId);

            // An area is needed to make the welcome mail. A web request has one; a bare console run does not.
            $state = $this->get(State::class);

            try {
                $state->getAreaCode();
            } catch (LocalizedException) {
                $state->setAreaCode(Area::AREA_FRONTEND);
            }

            $emulation = $this->get(Emulation::class);
            $emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);

            $customer = ObjectManager::getInstance()->create(CustomerInterfaceFactory::class)->create();
            $customer->setEmail($email);
            // Both names are required by Magento. A request an agent started may not carry them yet; the person can correct them.
            $firstname = \trim((string) ($data['firstname'] ?? ''));
            $lastname = \trim((string) ($data['lastname'] ?? ''));
            $customer->setFirstname($firstname !== '' ? $firstname : (string) \strstr($email, '@', true));
            $customer->setLastname($lastname !== '' ? $lastname : '-');
            $customer->setStoreId((int) $store->getId());
            $customer->setWebsiteId((int) $store->getWebsiteId());

            $groupIds = \array_values(\array_filter(\array_map('intval', (array) ($data['groupIds'] ?? []))));

            if ($groupIds !== []) {
                $customer->setGroupId($groupIds[0]);
            }

            $created = $this->get(AccountManagementInterface::class)->createAccount($customer, null, '');
            $result = ['ok' => true, 'platformUserId' => (int) $created->getId(), 'username' => $email, 'passwordSetByHost' => true] + $result;
        } catch (InputMismatchException) {
            // Lost a race with another request making the same address
            $result = ['code' => 'email_taken', 'platformUserId' => $this->getUserIdByUsername($email), 'username' => $email, 'message' => 'An account with that e-mail address exists already.'] + $result;
        } catch (Throwable $e) {
            KLog::log('createPlatformUser (' . $context . ') refused by Magento: ' . $e->getMessage(), 'error');
            $result = ['code' => 'refused_by_host', 'message' => $e->getMessage()] + $result;
        } finally {
            $emulation?->stopEnvironmentEmulation();
        }

        return $result;
    }

    /**
     * Magento sends its own "set your password" mail for an account CBX makes for somebody else (createPlatformUser()).
     */
    public function hostSetsPasswords(): bool
    {
        return true;
    }

    /**
     * An account made on the way to a quote request or an order is not signed in to: the visitor gets in with the link of the mail.
     */
    public function signsInSilentAccounts(): bool
    {
        return false;
    }

    /**
     * Customer accounts are opened on Magento's own form (customer/account/create), where Magento asks for what its accounts carry.
     */
    public function ownsCustomerRegistration(): bool
    {
        return true;
    }

    /**
     * Through Magento's own reset: a one-off token, then AccountManagement::resetPassword() - Magento's password rules, its hash, the
     * count of wrong passwords cleared, and the other sessions ended as on a password change. A stored hash is no password to set
     * (ConfigboxUserHelper::changeUserPassword() rolls back with the encoded old one): refused.
     */
    public function changeUserPassword(int $userId, string $passwordClear): bool
    {
        if ($passwordClear === '' || $userId <= 0) {
            return false;
        }

        // hash:salt:version, as Magento stores it
        if (\preg_match('/^[0-9a-f]{32,}:[^:]*:[0-9_:]+$/i', $passwordClear) === 1) {
            return false;
        }

        try {
            $customer = $this->get(CustomerRepositoryInterface::class)->getById($userId);
            /** @var \Magento\Customer\Model\AccountManagement $accounts */
            $accounts = $this->get(AccountManagementInterface::class);
            $token = \bin2hex(\random_bytes(16));
            $accounts->changeResetPasswordLinkToken($customer, $token);

            return (bool) $accounts->resetPassword((string) $customer->getEmail(), $token, $passwordClear);
        } catch (Throwable $e) {
            KLog::log('Magento refused the new password of customer ' . $userId . ': ' . $e->getMessage(), 'warning');

            return false;
        }
    }

    /**
     * Compares only. A sign-in goes through authenticate(), which counts wrong passwords and locks.
     */
    public function passwordsMatch(string $passwordClear, string $passwordEncrypted): bool
    {
        if ($passwordClear === '' || $passwordEncrypted === '') {
            return false;
        }

        try {
            return (bool) $this->get(EncryptorInterface::class)->validateHash($passwordClear, $passwordEncrypted);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Magento's own rule (AccountManagement::checkPasswordStrength()): its minimum length and number of kinds of characters.
     */
    public function passwordMeetsStandards(string $password): bool
    {
        $standards = $this->getPasswordStandards();

        if (\mb_strlen($password) < $standards['length']) {
            return false;
        }

        $kinds = 0;

        foreach (['/[0-9]/', '/[A-Z]/', '/[a-z]/', '/[^a-zA-Z0-9]/'] as $pattern) {
            $kinds += \preg_match($pattern, $password);
        }

        return $kinds >= $standards['kinds'];
    }

    public function getPasswordStandardsText(): string
    {
        $standards = $this->getPasswordStandards();

        if ($standards['kinds'] <= 1) {
            return \sprintf(KText::_('PASSWORD_RULE_LENGTH', 'At least %s characters'), $standards['length']) . '.';
        }

        return \sprintf(KText::_('PASSWORD_RULE_LENGTH_AND_KINDS', 'At least %s characters, with at least %s of these: small letters, capital letters, digits, special characters.'), $standards['length'], $standards['kinds']);
    }

    public function getHostPasswordRules(): ?array
    {
        return null;
    }

    /**
     * Lifts Magento's own lock of a customer (Customer > Account Information > Lock), as Magento's admin does.
     */
    public function clearPlatformSignInLock(int $platformUserId): void
    {
        try {
            $this->get(AuthenticationInterface::class)->unlock($platformUserId);
        } catch (Throwable $e) {
            KLog::log('Could not lift Magento\'s lock of customer ' . $platformUserId . ': ' . $e->getMessage(), 'warning');
        }
    }

    public function removeOtherAccess(int $platformUserId): void
    {
    }

    public function getError(): string
    {
        return ($this->errors !== []) ? (string) \end($this->errors) : '';
    }

    /**
     * Stores > Configuration > Customers > Customer Configuration > Password Options, read without a store, as Magento does when it
     * checks a password.
     *
     * @return array{length: int, kinds: int}
     */
    protected function getPasswordStandards(): array
    {
        $config = $this->get(ScopeConfigInterface::class);

        return [
            'length' => \max(1, (int) $config->getValue('customer/password/minimum_password_length')),
            'kinds' => (int) $config->getValue('customer/password/required_character_classes_number'),
        ];
    }

    /**
     * @param array<string, mixed> $data storeId, else locale
     */
    protected function getStoreForNewCustomer(array $data): int
    {
        if (!empty($data['storeId'])) {
            return (int) $this->get(StoreManagerInterface::class)->getStore((int) $data['storeId'])->getId();
        }

        $urls = ($this->urls instanceof MagentoUrls) ? $this->urls : new MagentoUrls();

        return $urls->getStoreIdForLanguage((string) ($data['locale'] ?? ''));
    }

    /**
     * Makes this answer replace Magento's X-Magento-Vary cookie, so the next page is not taken from the page cache for the visitor of
     * before: the cookie is written from the HTTP context filled at the START of the request, and a sign-in by XHR happens later.
     * Signed out, the cookie goes (the next page is a guest's). Signed in, it gets a value no page is cached under (context
     * cbx_signed_in): the next page misses the cache, is made for whoever is signed in, and sets the right one.
     */
    protected function dropPageCacheContext(bool $signedIn): void
    {
        try {
            $context = $this->get(HttpContext::class);

            foreach (\array_keys((array) $context->getData()) as $name) {
                $context->unsValue($name);
            }

            // For an answer that leaves without Magento's response object (CBX's XHR answers)
            $cookies = $this->get(PhpCookieManager::class);
            $factory = $this->get(CookieMetadataFactory::class);

            if ($signedIn) {
                $context->setValue('cbx_signed_in', '1', '0');
                $metadata = $factory->createSensitiveCookieMetadata([
                    CookieMetadata::KEY_DURATION => (int) $this->get(SessionConfig::class)->getCookieLifetime(),
                    CookieMetadata::KEY_SAME_SITE => 'Lax',
                ])->setPath('/');
                $cookies->setSensitiveCookie('X-Magento-Vary', (string) $context->getVaryString(), $metadata);
            } elseif ($cookies->getCookie('X-Magento-Vary')) {
                $cookies->deleteCookie('X-Magento-Vary', $factory->createCookieMetadata()->setPath('/'));
            }
        } catch (Throwable $e) {
            KLog::log('Could not reset Magento\'s page cache context after a sign-in or sign-out: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * Drops mage-cache-sessid and has the next page reload every section of customer-data.js (cookie section_data_clean): it reloads
     * only the sections a POST touched as Magento's jQuery saw it, and CBX signs in through its own.
     */
    protected function dropPrivateContentCookie(): void
    {
        try {
            $cookies = $this->get(PhpCookieManager::class);
            $factory = $this->get(CookieMetadataFactory::class);

            if ($cookies->getCookie('mage-cache-sessid')) {
                $cookies->deleteCookie('mage-cache-sessid', $factory->createCookieMetadata()->setPath('/'));
            }

            $public = $factory->createPublicCookieMetadata();
            $public->setPath('/');
            $public->setDuration(3600);
            $public->setHttpOnly(false);
            // A word, not '1': the script reads it through jquery-storageapi, which makes '1' the number 1, and underscore's isEmpty()
            // calls every number empty
            $cookies->setPublicCookie('section_data_clean', 'cbx-sign-in', $public);
        } catch (Throwable $e) {
            KLog::log('Could not delete the cookie mage-cache-sessid: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function get(string $class): object
    {
        return ObjectManager::getInstance()->get($class);
    }
}
