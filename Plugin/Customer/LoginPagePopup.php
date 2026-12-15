<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Block\Account\AuthenticationPopup;
use Rovexo\Cbx\Model\LoginPage;

/**
 * window.authenticationPopup.cbxSignInUrl: ConfigBox's sign-in page coming back to the checkout, while
 * the store's "Sign-in page" setting is ConfigBox's. The mini cart's "Proceed to Checkout" for a guest
 * (where guest checkout is off) goes there instead of opening Magento's sign-in popup
 * (view/frontend/web/js/authentication-popup-mixin.js).
 */
class LoginPagePopup
{
    /** @var LoginPage */
    private $loginPage;

    public function __construct(LoginPage $loginPage)
    {
        $this->loginPage = $loginPage;
    }

    /**
     * @param AuthenticationPopup $subject
     * @param array $result
     * @return array
     */
    public function afterGetConfig(AuthenticationPopup $subject, $result)
    {
        $url = $this->loginPage->checkoutSignInUrl();
        if ($url !== '') {
            $result['cbxSignInUrl'] = $subject->escapeUrl($url);
        }
        return $result;
    }
}
