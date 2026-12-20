/**
 * Keeps Magento's header row and the browser tab on the title of the ConfigBox screen on show, when ConfigBox
 * exchanges the screen without a page load (saving a new record, "back to the list"). The first title comes from
 * the server: Block\Adminhtml\Configbox::takeScreenTitle(), which follows the same rule - a plain heading moves
 * to the header row, one with more than text in it (a badge) stays where it is.
 *
 * Plain script, ES2021 at most (the project's ceiling).
 */
(() => {
    'use strict';

    const update = () => {
        const heading = document.querySelector('.page-title-wrapper .page-title, .page-header h1.page-title, h1.page-title');
        const content = document.querySelector('#anchor-content');
        if (!heading || !content) {
            return;
        }
        // A screen in a modal window keeps its own heading
        const own = [...content.querySelectorAll('h1.cb-title')].find((el) => !el.closest('.modal, [role="dialog"]'));
        if (!own || own.childElementCount || own.textContent.trim() === '') {
            return;
        }
        own.classList.add('cbx-title-in-header');
        const title = own.textContent.trim();
        const shown = heading.textContent.trim();
        if (title === shown) {
            return;
        }
        heading.textContent = title;
        document.title = document.title.startsWith(shown) ? title + document.title.slice(shown.length) : title;
    };

    const start = () => {
        const content = document.querySelector('#anchor-content');
        if (!content) {
            return;
        }
        let waiting = false;
        new MutationObserver(() => {
            if (!waiting) {
                waiting = true;
                requestAnimationFrame(() => {
                    waiting = false;
                    update();
                });
            }
        }).observe(content, { childList: true, subtree: true });
        update();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
