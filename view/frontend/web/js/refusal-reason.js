/**
 * The reason ConfigBox refused Add to Cart, brought into view on the page the customer comes back to (the product
 * page, or the cart's "edit"). Magento reloads that page after the refusal; the browser puts back the old scroll
 * position, near the button, while Magento's messages area is at the top of the page.
 *
 * The reason is the notice whose text is marked with the class cb-refusal-reason (Plugin\Checkout\CartAddRefusalCookie).
 * Once the page has loaded and the browser has put its position back, it is scrolled to the middle of the view, once:
 * not if it is in view already, not if the customer has scrolled, tapped or pressed a key since the page came, without
 * animation where the system asks for reduced motion. The keyboard focus stays where it is; the messages area is
 * Magento's role="alert" region.
 *
 * Loaded by the module's catalog_product_view.xml (block cbx.refusal.reason); a theme removes or replaces it there.
 */
define([], function () {
    'use strict';

    const MARK = '.page.messages .cb-refusal-reason';
    const WAIT = 10000;

    return function () {
        let moved = false;
        const moving = () => { moved = true; };
        ['wheel', 'touchstart', 'keydown', 'pointerdown'].forEach((type) => {
            window.addEventListener(type, moving, { once: true, passive: true, capture: true });
        });

        const inView = (element) => {
            const box = element.getBoundingClientRect();
            return box.top >= 0 && box.bottom <= (window.innerHeight || document.documentElement.clientHeight);
        };
        const calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        let done = false;
        const show = (element) => {
            if (done) {
                return;
            }
            done = true;
            if (moved || inView(element)) {
                return;
            }
            element.scrollIntoView({ block: 'center', behavior: calm ? 'auto' : 'smooth' });
            // The browser may still put its old position back: once more if the reason is out of view again
            window.setTimeout(() => {
                if (!moved && !inView(element)) {
                    element.scrollIntoView({ block: 'center', behavior: 'auto' });
                }
            }, 1000);
        };

        const look = () => {
            const found = document.querySelector(MARK);
            if (found) {
                show(found);
                return;
            }
            const area = document.querySelector('.page.messages') || document.body;
            const watch = new MutationObserver(() => {
                const appeared = document.querySelector(MARK);
                if (appeared) {
                    watch.disconnect();
                    show(appeared);
                }
            });
            watch.observe(area, { childList: true, subtree: true });
            window.setTimeout(() => watch.disconnect(), WAIT);
        };

        // After the load event and the next frame: the browser has put the old scroll position back by then
        const start = () => window.requestAnimationFrame(() => window.requestAnimationFrame(look));
        if (document.readyState === 'complete') {
            start();
        } else {
            window.addEventListener('load', start, { once: true });
        }
    };
});
