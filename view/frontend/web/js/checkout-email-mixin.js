/**
 * The line under the checkout's e-mail field, for a guest whose order makes an account (window.checkoutConfig.
 * cbxGuestAccountHint, set by Model\Checkout\GuestAccountConfigProvider; '' keeps Magento's line). Given as the
 * translation of Magento's sentence, so it also works in a theme with a template of its own.
 */
define(['jquery', 'mage/translate'], function ($) {
    'use strict';

    return function (Component) {
        const hint = window.checkoutConfig?.cbxGuestAccountHint ?? '';

        if (hint) {
            $.mage.translate.add('You can create an account after checkout.', hint);
        }

        return Component;
    };
});
