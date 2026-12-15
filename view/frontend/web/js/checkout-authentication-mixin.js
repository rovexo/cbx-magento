/**
 * The checkout's "Sign In" button (Magento_Checkout/js/view/authentication): goes to ConfigBox's sign-in
 * page instead of opening Magento's login dropdown, coming back to the checkout, while the store's
 * "Sign-in page" setting is ConfigBox's (window.checkoutConfig.cbxSignInUrl, set by
 * Model\Checkout\SignInConfigProvider).
 *
 * The dropdown opens from a modal widget bound to [data-trigger=authentication]; a listener on the
 * document in the CAPTURE phase runs before it and stops the click there. The e-mail step's inline
 * password field (for an address that has an account) stays Magento's: it is a form in the checkout,
 * not a way to a sign-in page.
 */
define([], function () {
    'use strict';

    let bound = false;

    return function (Component) {
        return Component.extend({
            initialize: function () {
                this._super();

                const url = window.checkoutConfig?.cbxSignInUrl ?? '';

                if (url && !bound) {
                    bound = true;
                    document.addEventListener('click', (event) => {
                        if (event.target instanceof Element && event.target.closest('[data-trigger="authentication"]')) {
                            event.preventDefault();
                            event.stopImmediatePropagation();
                            window.location.href = url;
                        }
                    }, true);
                }

                return this;
            }
        });
    };
});
