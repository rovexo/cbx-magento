<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Controller\Account\Login;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Controller\Result\RedirectFactory;
use Rovexo\Cbx\Model\LoginPage;

/**
 * Magento's login page itself, for a guest, while the "Sign-in page" setting is ConfigBox's: a redirect
 * to ConfigBox's page. This is the one place every guest redirect ends up - Session::authenticate()
 * (customer/account/*, wishlist, newsletter, order history, ...) builds customer/account/login
 * directly, not through Customer\Model\Url, so the URL plugin alone would miss them.
 *
 * The way back is the login address's `referer`, else the page Magento remembered before sending the
 * guest here; ConfigboxLoginHelper drops it when it names another site.
 *
 * A customer already signed in goes on to Magento's own handling (its redirect to the account).
 *
 * Also in the "Magento's login" setting, once: right after Magento's form refused a right password because
 * the account signs in with a second step (SecondSignInStep sets the flag; reading it clears it).
 */
class LoginPageRedirect
{
    /** @var LoginPage */
    private $loginPage;

    /** @var CustomerSession */
    private $customerSession;

    /** @var RedirectFactory */
    private $redirectFactory;

    public function __construct(LoginPage $loginPage, CustomerSession $customerSession, RedirectFactory $redirectFactory)
    {
        $this->loginPage = $loginPage;
        $this->customerSession = $customerSession;
        $this->redirectFactory = $redirectFactory;
    }

    /**
     * @param Login $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundExecute(Login $subject, callable $proceed)
    {
        if ($this->customerSession->isLoggedIn()) {
            return $proceed();
        }

        // Magento's form just refused a right password because the account has a second sign-in step
        // (SecondSignInStep): ConfigBox's page asks for it - there whatever the "Sign-in page" setting.
        $secondStep = (bool) $this->customerSession->getData(SecondSignInStep::SESSION_KEY, true);

        if (!$secondStep && !$this->loginPage->usesOwnPage()) {
            return $proceed();
        }

        $referer = (string) $subject->getRequest()->getParam('referer', '');
        $own = $this->loginPage->ownLoginUrl($this->loginPage->returnUrlFrom($referer));

        if ($own === '') {
            return $proceed();
        }

        return $this->redirectFactory->create()->setUrl($own);
    }
}
