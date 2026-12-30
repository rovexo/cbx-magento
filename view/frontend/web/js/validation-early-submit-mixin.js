/**
 * "Add to Cart" before the configurator is ready.
 *
 * The ConfigBox field of the product page (product/view/options/type/configbox-configurator.phtml) names the validation
 * rule configbox_m2_validation in the page's HTML, but the rule is added by ConfigBox's m2.js only once that has loaded.
 * A click before that made jQuery Validate call a rule that was not there: it threw, and the browser then sent the form
 * plainly, so a configuration nobody had checked went into the cart.
 *
 * This mixin loads together with mage/validation, so the rule exists whenever Magento can validate. Until m2.js replaces
 * it, the stand-in marks the form as waiting (data-cb-submit-waiting), shows the button busy as the submit guard does
 * (class cb-is-waiting, aria-busy) and answers "not yet". m2.js takes a waiting form over and carries the add out once the
 * configurator has settled. A rule that is there already is left alone, whichever script came first.
 *
 * If m2.js does not come within LIMIT_MS of the click (blocked, the network gone, or an older m2.js that does not know the
 * mark), the stand-in ends the wait as the submit guard does: the button is usable again and the note "not added to the
 * cart" (the configurator's data-not-loaded-text, class cb-not-carted) stands under it. The mark is gone then, so an m2.js
 * that comes later carts nothing the shopper has given up on.
 */
define(['jquery'], function ($) {
    'use strict';

    /**
     * How long a click waits for m2.js to take it over. Longer than the submit guard's SCRIPT_LIMIT_MS (10 s), which counts
     * from a script that is there already: this wait also covers m2.js and the configurator loading at all, which on a slow
     * line or a cold page takes more than 10 s (measured on a dev site: an 8 s late m2.js took over after more than 10 s).
     */
    const LIMIT_MS = 30000;

    const showBusy = function (form, busy) {
        const button = form.querySelector('[type="submit"]');
        if (button) {
            button.classList.toggle('cb-is-waiting', busy);
            button.setAttribute('aria-busy', String(busy));
        }
    };

    const giveBack = function (form) {
        delete form.dataset.cbSubmitWaiting;
        showBusy(form, false);
        const text = document.querySelector('.view-m2configurator')?.dataset.notLoadedText;
        if (!text) {
            return;
        }
        const note = document.createElement('div');
        note.className = 'message error cb-not-carted';
        note.setAttribute('role', 'alert');
        const inner = document.createElement('div');
        inner.textContent = text;
        note.append(inner);
        const button = form.querySelector('[type="submit"]');
        (button?.closest('.actions') ?? button ?? form.lastElementChild).after(note);
    };

    const standIn = function (value, element) {
        const form = element.form;
        if (form && !form.dataset.cbSubmitWaiting) {
            form.dataset.cbSubmitWaiting = '1';
            form.querySelector('.cb-not-carted')?.remove();
            showBusy(form, true);
            window.setTimeout(function () {
                // Still marked: m2.js has not taken the form over.
                if (form.dataset.cbSubmitWaiting) {
                    giveBack(form);
                }
            }, LIMIT_MS);
        }
        return false;
    };

    return function (validation) {
        if ($.validator && !$.validator.methods.configbox_m2_validation) {
            $.validator.addMethod('configbox_m2_validation', standIn, '');
        }
        return validation;
    };
});
