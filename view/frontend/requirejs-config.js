/**
 * The store's "Sign-in page" setting (ConfigBox Settings > Customer sign-in): while it is ConfigBox's,
 * the checkout's ways to sign in lead to ConfigBox's sign-in page instead of opening Magento's forms.
 * The address comes from the server (cbxSignInUrl in window.checkoutConfig / window.authenticationPopup);
 * without it, Magento's own behaviour is untouched.
 */
var config = {
    config: {
        mixins: {
            'Magento_Customer/js/model/authentication-popup': {
                'Rovexo_Cbx/js/authentication-popup-mixin': true
            },
            'Magento_Checkout/js/view/authentication': {
                'Rovexo_Cbx/js/checkout-authentication-mixin': true
            }
        }
    }
};
