<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * The guard for ConfigBox's account security (authenticator app, backup codes, passkeys) on Magento's own
 * ways to sign in. AccountManagement::authenticate() is what every one of them calls after the address and
 * password: customer/account/loginPost, the checkout's AJAX login (customer/ajax/login), REST and GraphQL
 * customer tokens (CustomerTokenService). This runs after it - only for a right password - and refuses an
 * account that has a second sign-in step: Magento's forms cannot ask for it, ConfigBox's sign-in page can.
 *
 * - ConfigBox's own sign-in checks the password through the same method
 *   (Host\MagentoHostUsers::authenticate() sets KenedoPlatformMagento2::$checkingPasswordForConfigbox) and asks for the second
 *   step itself: let through.
 * - Magento's login form: refused with a sentence, and the customer session remembers it so the login
 *   page sends the browser on to ConfigBox's sign-in page (LoginPageRedirect), whatever the "Sign-in
 *   page" setting.
 * - The sign-in inside the checkout, and Magento's popup (customer/ajax/login): the same, sent on by
 *   SecondStepFromCheckout.
 * - REST / GraphQL customer tokens: refused - by decision (2026-12-13, cbx-joomla's recommendation; Martin
 *   to confirm). A token would be a way past the second step. Such a customer's integration uses a
 *   ConfigBox API key instead.
 * - ConfigBox cannot boot: the sign-in goes through and it is logged. A broken ConfigBox must not lock
 *   every customer out of the store.
 *
 * Registered in etc/di.xml (all areas - webapi_rest and graphql included), which is what
 * Rovexo_Cbx_KenedoLoader reads to switch account security on
 * (KenedoPlatformMagento2::$signInGuardInstalled).
 *
 * @see docs/technical/com_configbox_account_security.md, "Wiring on Magento 2"
 */
class SecondSignInStep
{
    /** The customer session key LoginPageRedirect reads: the last password sign-in needs the second step. */
    public const SESSION_KEY = 'cbx_second_signin_step';

    /** What the customer reads when a sign-in of Magento's is refused */
    public const REFUSAL = 'This account is protected with a second sign-in step. Please sign in on the store\'s sign-in page, which asks for it.';

    /** @var CustomerSession */
    private $customerSession;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(CustomerSession $customerSession, LoggerInterface $logger)
    {
        $this->customerSession = $customerSession;
        $this->logger = $logger;
    }

    /**
     * @param AccountManagementInterface $subject
     * @param CustomerInterface $customer
     * @return CustomerInterface
     * @throws LocalizedException The account signs in with a second step
     */
    public function afterAuthenticate(AccountManagementInterface $subject, $customer)
    {
        if (!$this->bootConfigbox()) {
            return $customer;
        }

        if (\KenedoPlatformMagento2::$checkingPasswordForConfigbox) {
            return $customer;
        }

        try {
            // The account's own second step, and the store's rule: a passkey "Required", a sign-in reset that waits for its link
            $needsStep = \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Customer\AccountSecurity\SignInRequirement::class)->needsSecondStep((int) $customer->getId());
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: could not check the second sign-in step of customer ' . (int) $customer->getId() . ', sign-in let through: ' . $e->getMessage());
            return $customer;
        }

        if (!$needsStep) {
            return $customer;
        }

        try {
            $this->customerSession->setData(self::SESSION_KEY, true);
        } catch (\Throwable $e) {
            // No session (a token request) - the refusal below is all there is to do.
        }

        throw new LocalizedException(__(self::REFUSAL));
    }

    /**
     * @return bool Whether ConfigBox is booted (booting it when it is not yet)
     */
    private function bootConfigbox(): bool
    {
        if (class_exists('KenedoPlatformMagento2', false) && defined('KENEDO_INIT_DONE')) {
            return true;
        }

        try {
            (new KenedoLoader())->initKenedo();
            \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            return class_exists('KenedoPlatformMagento2');
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox could not boot for the second sign-in step check, sign-in let through: ' . $e->getMessage());
            return false;
        }
    }
}
