<?php
namespace Rovexo\Cbx\Model\Checkout;

use Magento\Checkout\Model\ConfigProviderInterface;
use Rovexo\Cbx\Model\LoginPage;

/**
 * window.checkoutConfig.cbxSignInUrl: ConfigBox's sign-in page coming back to the checkout, while the
 * store's "Sign-in page" setting is ConfigBox's ('' otherwise). The checkout's "Sign In" button goes
 * there instead of opening Magento's login dropdown (view/frontend/web/js/checkout-authentication-mixin.js).
 */
class SignInConfigProvider implements ConfigProviderInterface
{
    /** @var LoginPage */
    private $loginPage;

    public function __construct(LoginPage $loginPage)
    {
        $this->loginPage = $loginPage;
    }

    public function getConfig()
    {
        return ['cbxSignInUrl' => $this->loginPage->checkoutSignInUrl()];
    }
}
