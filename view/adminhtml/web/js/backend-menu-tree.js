/**
 * The product tree in the CBX flyout of Magento's admin menu.
 *
 * Plugin\Adminhtml\BackendMenu gives the flyout a column with an empty .cb-mage-tree box that names the
 * tree view's URL (controller=adminproducttree, output_mode=view_only). This script fills it when the
 * CBX entry is opened - every time, so a product added a minute ago is there - and makes it work without
 * ConfigBox's own scripts, which are not on Magento's other admin pages:
 *
 * - branches open and close, and stay as the user left them (localStorage, per browser);
 * - the record on show (a product, page, question or answer edit screen) is marked, its branch opened;
 * - the search box filters products by title, like the tree on the ConfigBox page did;
 * - every name and "Add ..." link is a plain link: it loads the screen as a page.
 *
 * Editing the structure - copy, remove, drag to reorder - is left to the screens themselves (their lists
 * have Copy, Remove and ordering); the tree in a menu is for finding things.
 *
 * Plain script, no ConfigBox or Magento modules: loaded on every admin page by layout default.xml.
 * ES2021 at most (the project's ceiling).
 */
(() => {
	'use strict';

	const STORAGE_KEY = 'cbMageTreeOpen';

	/** Edit screens and the tree item each one marks: controller name -> id prefix of the tree's <li>. */
	const RECORD_TYPES = {
		adminproducts: 'product',
		adminpages: 'page',
		adminquestions: 'question',
		adminanswers: 'answer',
	};

	let box = null;
	let loading = false;
	let searchText = '';

	function readOpenIds() {
		try {
			const ids = JSON.parse(window.localStorage.getItem(STORAGE_KEY) || '[]');
			return Array.isArray(ids) ? ids : [];
		}
		catch (e) {
			return [];
		}
	}

	function writeOpenIds() {
		const ids = Array.from(box.querySelectorAll('.cb-tree-trigger.trigger-opened'))
			.map((trigger) => trigger.closest('li')?.id)
			.filter(Boolean);
		try {
			window.localStorage.setItem(STORAGE_KEY, JSON.stringify(ids));
		}
		catch (e) {
			// Storage full or blocked: the tree still works, it just forgets.
		}
	}

	function setOpen(li, open) {
		const row = li.querySelector(':scope > div');
		const trigger = row?.querySelector(':scope > .cb-tree-trigger');
		const sublist = row?.querySelector(':scope > .cb-tree-sublist');
		if (!trigger || !sublist) {
			return;
		}
		trigger.classList.toggle('trigger-opened', open);
		sublist.classList.toggle('cb-tree-open', open);
	}

	/** The record the page shows, as the id of its tree item ('question-12'), or '' on other pages. */
	function currentRecordId() {
		const match = window.location.pathname.match(/\/controller\/(admin[a-z]+)\/(?:[^?#]*\/)?task\/edit\/(?:[^?#]*\/)?id\/(\d+)/)
			|| window.location.pathname.match(/\/controller\/(admin[a-z]+)\/(?:[^?#]*\/)?id\/(\d+)\/(?:[^?#]*\/)?task\/edit/);
		if (!match || !RECORD_TYPES[match[1]] || match[2] === '0') {
			return '';
		}
		return RECORD_TYPES[match[1]] + '-' + match[2];
	}

	/**
	 * Caps the product list so the tree column ends where the flyout would end without it: the flyout
	 * grows with its content, so a long tree would otherwise stretch it far below the window. The
	 * flyout's own height is measured with the list collapsed; the window's height caps it as well.
	 */
	function fitHeight() {
		const list = box?.querySelector('.cb-tree-product-list');
		const flyout = box?.closest('.submenu');
		if (!list || !flyout || !flyout.offsetParent) {
			return;
		}
		const scrollTop = list.scrollTop;
		list.style.maxHeight = '0px';
		const flyoutBottom = flyout.getBoundingClientRect().bottom;
		const bottom = Math.min(flyoutBottom, window.innerHeight) - 30;
		const available = Math.max(160, Math.floor(bottom - list.getBoundingClientRect().top));
		list.style.maxHeight = available + 'px';
		list.scrollTop = scrollTop;
	}

	/** Scrolls the list (only the list, never the page) so the record on show is in view. */
	function revealActive() {
		const list = box?.querySelector('.cb-tree-product-list');
		const active = list?.querySelector('li.active > div');
		if (!list || !active) {
			return;
		}
		const top = active.getBoundingClientRect().top - list.getBoundingClientRect().top + list.scrollTop;
		if (top < list.scrollTop || top > list.scrollTop + list.clientHeight - 24) {
			list.scrollTop = Math.max(0, top - list.clientHeight / 3);
		}
	}

	function applySearch() {
		const text = searchText.toLowerCase();
		box.querySelectorAll('.cb-tree-product:not(.cb-tree-add)').forEach((product) => {
			const title = product.querySelector('.cb-tree-product-edit')?.textContent.toLowerCase() ?? '';
			product.hidden = text !== '' && !title.includes(text);
		});
	}

	/** Takes the tree view's HTML and puts its product list, made menu-ready, into the box. */
	function render(html) {
		const doc = new DOMParser().parseFromString(html, 'text/html');
		const list = doc.querySelector('.cb-tree-product-list');
		if (!list) {
			return;
		}

		// Structure editing stays on the screens; links are page loads, not ConfigBox's in-page loads.
		list.querySelectorAll('.trigger-remove, .trigger-copy').forEach((el) => el.remove());
		list.querySelectorAll('.ajax-target-link').forEach((el) => el.classList.remove('ajax-target-link'));
		list.querySelectorAll('.active').forEach((el) => el.classList.remove('active'));
		list.querySelectorAll('.trigger-opened').forEach((el) => el.classList.remove('trigger-opened'));
		list.querySelectorAll('.cb-tree-open').forEach((el) => el.classList.remove('cb-tree-open'));
		list.removeAttribute('data-update-url');

		const search = document.createElement('input');
		search.type = 'search';
		search.className = 'cb-mage-tree-search';
		search.placeholder = box.dataset.searchPlaceholder || 'Search products';
		search.value = searchText;
		search.setAttribute('aria-label', search.placeholder);

		box.replaceChildren(search, document.adoptNode(list));

		readOpenIds().forEach((id) => {
			const li = box.querySelector('#' + CSS.escape(id));
			if (li) {
				setOpen(li, true);
			}
		});

		const current = currentRecordId();
		const currentLi = current ? box.querySelector('#' + CSS.escape(current)) : null;
		if (currentLi) {
			currentLi.classList.add('active');
			let parent = currentLi.parentElement?.closest('li');
			while (parent && box.contains(parent)) {
				setOpen(parent, true);
				parent = parent.parentElement?.closest('li');
			}
		}

		applySearch();
		box.classList.add('cb-mage-tree--loaded');
		fitHeight();
		revealActive();
	}

	async function load() {
		if (!box || loading) {
			return;
		}
		loading = true;
		box.classList.add('cb-mage-tree--loading');
		try {
			const response = await fetch(box.dataset.treeUrl, {
				credentials: 'same-origin',
				headers: {'X-Requested-With': 'XMLHttpRequest'},
			});
			if (response.ok) {
				render(await response.text());
			}
		}
		catch (e) {
			// Offline or a failed request: the heading still links to the product list.
		}
		finally {
			loading = false;
			box.classList.remove('cb-mage-tree--loading');
		}
	}

	function init() {
		box = document.querySelector('.cb-mage-tree[data-tree-url]');
		if (!box) {
			return;
		}
		const entry = box.closest('li.item-configbox, [data-ui-id="menu-rovexo-cbx-configbox"]');
		const entryLink = entry?.querySelector(':scope > a');

		// Opening the CBX entry loads the tree; pointing at it starts the request a moment earlier.
		entryLink?.addEventListener('click', load);
		entryLink?.addEventListener('pointerenter', () => {
			if (!box.classList.contains('cb-mage-tree--loaded')) {
				load();
			}
		});

		// The flyout is laid out only once it shows: measure when Magento marks the entry open (_show),
		// and again when the window changes.
		if (entry) {
			new MutationObserver(() => {
				if (entry.classList.contains('_show')) {
					fitHeight();
					revealActive();
				}
			}).observe(entry, {attributes: true, attributeFilter: ['class']});
		}
		window.addEventListener('resize', fitHeight);

		box.addEventListener('click', (event) => {
			const trigger = event.target.closest('.cb-tree-trigger');
			if (!trigger || !box.contains(trigger)) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			const li = trigger.closest('li');
			if (trigger.classList.contains('cb-tree-has-children') && li) {
				setOpen(li, !trigger.classList.contains('trigger-opened'));
				writeOpenIds();
			}
		});

		box.addEventListener('input', (event) => {
			if (event.target.classList.contains('cb-mage-tree-search')) {
				searchText = event.target.value;
				applySearch();
			}
		});

		// Magento's menu handles keys for its own navigation; typing in the search box is not navigation.
		// Escape still goes through and closes the flyout.
		box.addEventListener('keydown', (event) => {
			if (event.target.classList.contains('cb-mage-tree-search') && event.key !== 'Escape') {
				event.stopPropagation();
			}
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	}
	else {
		init();
	}
})();
