/**
 * The store's "Sign-in page" setting (ConfigBox Settings > Customer sign-in): while it is ConfigBox's,
 * the sign-in popup in front of the checkout leads to ConfigBox's sign-in page instead of opening Magento's form.
 * The address comes from the server (cbxSignInUrl in window.authenticationPopup); without it, Magento's own
 * behaviour is untouched. Inside the checkout customers sign in in place, whatever the setting.
 *
 * The product page's ConfigBox field names the rule configbox_m2_validation, which ConfigBox's m2.js adds when it has
 * loaded. Until then a stand-in from mage/validation's mixin answers, so that an early "Add to Cart" waits instead of
 * failing (see js/validation-early-submit-mixin.js).
 */
var config = {
    config: {
        mixins: {
            'Magento_Customer/js/model/authentication-popup': {
                'Rovexo_Cbx/js/authentication-popup-mixin': true
            },
            'Magento_Checkout/js/view/form/element/email': {
                'Rovexo_Cbx/js/checkout-email-mixin': true
            },
            'mage/validation': {
                'Rovexo_Cbx/js/validation-early-submit-mixin': true
            }
        }
    }
};
