/**
 * Magento's cookie notice tells ConfigBox's consent module (configbox/consent) what the visitor agreed to. Magento's notice
 * asks once, for all cookies: a visitor who allowed them - now or on an earlier visit - grants every category ConfigBox
 * knows (statistics, marketing, external_media) through the window event `cbx:consent`. Magento keeps the answer in the
 * cookie user_allowed_save_cookie ({"<website id>": 1}); its notice triggers `user:allowed:save:cookie` on document when
 * the visitor clicks "Allow Cookies".
 *
 * Loaded only with Cookie Restriction Mode on (templates/cookie-consent.phtml).
 */
define(['jquery'], function ($) {
    'use strict';

    const allowed = function (cookieName, websiteId) {
        const match = document.cookie.match(new RegExp('(?:^|;\\s*)' + cookieName + '=([^;]*)'));
        if (!match) {
            return false;
        }
        try {
            const websites = JSON.parse(decodeURIComponent(match[1]));
            return Number(websites?.[websiteId]) === 1;
        } catch (e) {
            return false;
        }
    };

    return function (options) {
        const grant = function () {
            const detail = {};
            (options.categories || []).forEach((category) => {
                detail[category] = true;
            });
            window.dispatchEvent(new CustomEvent('cbx:consent', { detail: detail }));
        };

        if (allowed(options.cookieName, options.websiteId)) {
            grant();
        }
        $(document).on('user:allowed:save:cookie', grant);
    };
});
