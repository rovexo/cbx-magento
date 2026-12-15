/**
 * Magento's sign-in popup (the mini cart's "Proceed to Checkout" for a guest where guest checkout is off,
 * and every other showModal() caller): goes to ConfigBox's sign-in page instead, coming back to the
 * checkout, while the store's "Sign-in page" setting is ConfigBox's (window.authenticationPopup.cbxSignInUrl,
 * set by Plugin\Customer\LoginPagePopup).
 */
define([], function () {
    'use strict';

    return function (authenticationPopup) {
        const showModal = authenticationPopup.showModal;

        authenticationPopup.showModal = function () {
            const url = window.authenticationPopup?.cbxSignInUrl ?? '';
            if (url) {
                window.location.href = url;
                return;
            }
            return showModal.apply(this, arguments);
        };

        return authenticationPopup;
    };
});
