<?php

namespace Rovexo\Cbx\Plugin\Adminhtml;

use Magento\Backend\Block\Menu;

/**
 * Fills the CBX entry of Magento's admin menu with ConfigBox's own menu.
 *
 * menu.xml can only declare static entries, and the menu Magento builds from it is cached for every
 * user at once (Backend\Model\Menu\Config, CACHE_MENU_OBJECT), so entries added there would carry one
 * user's gates, badges and language to all of them. ConfigBox's menu is per user and per request
 * (ConfigboxAdminMenuHelper::getMenuSections() - gated, customized through onConfigboxGetAdminMenu,
 * translated). So this plugin leaves Magento's menu model alone: it takes the HTML the menu block has
 * rendered and swaps the list inside the CBX entry's flyout for one built from the menu sections.
 *
 * afterToHtml() wraps the block's public toHtml(), cache read included, so it runs on every request
 * even when the menu block itself came out of the block cache - counts and gates are always current.
 *
 * The markup is Magento's own (the level-1 / level-2 items, submenu-group-title, the column lists the
 * flyout lays out side by side), so Magento's CSS and its globalNavigation widget handle it as any
 * other flyout. The columns are arranged by kind (see renderSections()). The product tree is a view,
 * not a link: it gets a column of its own, first, under a "Products" heading that links to the product list. Its
 * branches are not rendered here - that would query every product, page, question and answer on every
 * admin page. The column carries the URL of the tree view (output_mode=view_only), and
 * view/adminhtml/web/js/backend-menu-tree.js loads it when the flyout opens. The ConfigBox pages draw
 * no menu column of their own on Magento (ConfigboxViewAdmin::$menuInHostMenu).
 *
 * Never fatal: if anything goes wrong the menu is returned as Magento rendered it, with the static
 * entry from menu.xml, so the admin keeps its navigation.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 * @see      \ConfigboxAdminMenuHelper::getMenuSections()
 */
class BackendMenu
{
    /** The group that ends the flyout's row (Martin, 2026-12-12). */
    const GROUP_LAST = 'adminmaterials';

    /** Groups that together have at most this many entries share one column. */
    const STACK_MAX_ITEMS = 8;

    /**
     * The flyout of menu.xml's Rovexo_Cbx::configbox entry starts here.
     */
    const ENTRY_MARKER = 'data-ui-id="menu-rovexo-cbx-configbox"';

    /**
     * After the menu block rendered (or came from the block cache)
     *
     * @param Menu   $subject The admin menu block
     * @param string $html    Its HTML
     *
     * @return string
     */
    public function afterToHtml(Menu $subject, $html)
    {
        if (!is_string($html) || strpos($html, self::ENTRY_MARKER) === false) {
            return $html;
        }

        try {
            if (!class_exists('ConfigboxAdminMenuHelper')) {
                return $html;
            }
            $items = $this->renderSections(\ConfigboxAdminMenuHelper::getMenuSections());
            if ($items === '') {
                return $html;
            }
            return $this->replaceEntryList($html, $items);
        } catch (\Throwable $e) {
            if (class_exists('KLog')) {
                \KLog::log('Magento admin menu: the CBX flyout keeps its static entry, building it failed. ' . $e->getMessage(), 'error');
            }
            return $html;
        }
    }

    /**
     * Swaps the inner list of the CBX entry's flyout. Magento renders it as
     * <li data-ui-id="menu-rovexo-cbx-configbox" ...> ... <div class="submenu"> ... <ul role="menu">
     * (the menu.xml children) </ul></div></li>; the menu.xml children have no lists of their own, so
     * the first </ul> after that list's start closes it.
     *
     * @param string $html  The menu's HTML
     * @param string $items The new list's items
     *
     * @return string
     */
    protected function replaceEntryList($html, $items)
    {
        $entryStart = strpos($html, self::ENTRY_MARKER);
        // Magento writes '<ul role="menu" >' (Block\Menu::renderNavigation()), a browser shows it
        // without the space - match the tag, not its spelling.
        if (!preg_match('/<ul\b[^>]*\brole="menu"[^>]*>/', $html, $match, PREG_OFFSET_CAPTURE, $entryStart)) {
            return $html;
        }
        $innerStart = $match[0][1] + strlen($match[0][0]);
        $innerEnd = strpos($html, '</ul>', $innerStart);
        if ($innerEnd === false) {
            return $html;
        }

        return substr($html, 0, $innerStart) . $items . substr($html, $innerEnd);
    }

    /**
     * The flyout's columns, laid out for the flyout rather than one per section (a column per section
     * left a group like Materials with plain links under it, and the links scattered over three
     * columns):
     *
     * 1. the product tree, in a column of its own;
     * 2. every plain link, in the definition's order, in one column - a little room where a new section
     *    starts (Dashboard, Calculations, Product Transfer | API Tokens, Webhooks, Settings, Help);
     * 3. the groups, shortest first - and Materials last whatever its size (Martin, 2026-12-12: it used to
     *    be the tallest and end the row by itself; Commerce outgrew it and pushed it off its place). Short
     *    neighbours share a column (AI Assistant over Automation), so the row fits a laptop's width:
     *    seven columns of a group each ran past 1,400 pixels and Commerce, the last one, was cut off.
     *
     * Only Materials is named; other entries added through onConfigboxGetAdminMenu fall into place by kind.
     *
     * @param array[] $sections See ConfigboxAdminMenuHelper::getMenuSections()
     *
     * @return string
     */
    protected function renderSections(array $sections)
    {
        $treeColumn = '';
        $links = '';
        $groups = array();
        $previousSection = null;

        foreach ($sections as $sectionId => $section) {
            foreach ((isset($section['items']) ? $section['items'] : array()) as $item) {
                if ($item['type'] === 'producttree') {
                    $treeColumn = $this->renderTreeColumn($item);
                    continue;
                }
                if ($item['type'] === 'group') {
                    $html = $this->renderItem($item, 1);
                    if ($html !== '') {
                        $groups[] = array(
                            'html' => $html,
                            'size' => count($item['children']),
                            'position' => count($groups),
                            'last' => (isset($item['id']) && $item['id'] === self::GROUP_LAST),
                        );
                    }
                    continue;
                }
                if ($links !== '' && $previousSection !== $sectionId) {
                    $item['cssClasses'] = trim((isset($item['cssClasses']) ? $item['cssClasses'] : '') . ' cb-mage-menu-item--section-start');
                }
                $html = $this->renderItem($item, 1);
                if ($html !== '') {
                    $links .= $html;
                    $previousSection = $sectionId;
                }
            }
        }

        // Shortest group first, Materials last; equal sizes keep the definition's order.
        usort($groups, function ($a, $b) {
            return ($a['last'] <=> $b['last']) ?: ($a['size'] <=> $b['size']) ?: ($a['position'] <=> $b['position']);
        });

        // Neighbours that together stay short share a column.
        $stacks = array();
        foreach ($groups as $group) {
            $last = count($stacks) - 1;
            if ($last >= 0 && !$group['last'] && !$stacks[$last]['last']
                && $stacks[$last]['size'] + $group['size'] <= self::STACK_MAX_ITEMS) {
                $stacks[$last]['html'] .= $group['html'];
                $stacks[$last]['size'] += $group['size'];
                continue;
            }
            $stacks[] = $group;
        }

        $columns = $treeColumn;
        if ($links !== '') {
            $columns .= '<li class="column cb-mage-menu-section cb-mage-menu-section-links"><ul role="menu">' . $links . '</ul></li>';
        }
        foreach ($stacks as $stack) {
            $columns .= '<li class="column cb-mage-menu-section cb-mage-menu-section-group"><ul role="menu">' . $stack['html'] . '</ul></li>';
        }

        return $columns;
    }

    /**
     * The product tree's column: a heading linking to the product list (Magento's group titles are not
     * links, so this one is an <a> styled as one), and the box the tree is loaded into.
     *
     * @param array $item The producttree item of the menu definition
     *
     * @return string
     */
    protected function renderTreeColumn(array $item)
    {
        $treeUrl = \KLink::getRoute(
            'index.php?option=com_configbox&controller=adminproducttree&output_mode=view_only&lang=' . \KText::getLanguageCode(),
            false
        );
        $title = $this->e($item['title']);
        $listLink = ($item['url'] !== '')
            ? '<a class="submenu-group-title cb-mage-tree-title" href="' . $this->e($item['url']) . '">' . $title . '</a>'
            : '<strong class="submenu-group-title" role="presentation">' . $title . '</strong>';

        return '<li class="column cb-mage-menu-section cb-mage-menu-section-tree"><ul role="menu">'
            . '<li data-ui-id="menu-rovexo-cbx-' . $this->e($item['cssName']) . '" class="item-' . $this->e($item['cssName'])
            . ' level-1 cb-mage-menu-item cb-mage-tree-item parent" role="menu-item">'
            . $listLink
            . '<div class="cb-mage-tree" data-tree-url="' . $this->e($treeUrl) . '"'
            . ' data-search-placeholder="' . $this->e(\KText::_('PRODUCT_TREE_SEARCH_PLACEHOLDER')) . '"></div>'
            . '</li></ul></li>';
    }

    /**
     * A link is a link at its level; a group is a level-1 heading with its children as level-2 links.
     *
     * @param array $item  An item of the menu definition
     * @param int   $level 1 or 2
     *
     * @return string
     */
    protected function renderItem(array $item, $level)
    {
        $classes = array('item-' . $item['cssName'], 'level-' . $level, 'cb-mage-menu-item');
        if (!empty($item['muted'])) {
            $classes[] = 'cb-mage-menu-item--muted';
        }
        if (!empty($item['cssClasses'])) {
            $classes[] = $item['cssClasses'];
        }

        $title = '<span>' . $this->e($item['title']) . '</span>';
        if ($item['note'] !== '') {
            $title .= ' <span class="cb-mage-menu-note">' . $this->e($item['note']) . '</span>';
        }
        if ($item['badge'] !== '' && $item['badge'] !== 0 && $item['badge'] !== '0') {
            $title .= ' <span class="cb-mage-menu-badge">' . $this->e($item['badge']) . '</span>';
        }
        $hint = ($item['hint'] !== '') ? ' title="' . $this->e($item['hint']) . '"' : '';
        $uiId = ' data-ui-id="menu-rovexo-cbx-' . $this->e($item['cssName']) . '"';

        if ($item['type'] === 'group') {
            $children = '';
            foreach ($item['children'] as $child) {
                $children .= $this->renderItem($child, $level + 1);
            }
            if ($children === '') {
                return '';
            }
            $classes[] = 'parent';
            return '<li' . $uiId . ' class="' . $this->e(implode(' ', $classes)) . '" role="menu-item">'
                . '<strong class="submenu-group-title" role="presentation"' . $hint . '>' . $title . '</strong>'
                . '<div class="submenu"><ul role="menu">' . $children . '</ul></div></li>';
        }

        if ($item['url'] === '') {
            return '';
        }

        return '<li' . $uiId . ' class="' . $this->e(implode(' ', $classes)) . '" role="menu-item">'
            . '<a href="' . $this->e($item['url']) . '"' . $hint . '>' . $title . '</a></li>';
    }

    /**
     * HTML-escape
     *
     * @param mixed $value Text
     *
     * @return string
     */
    protected function e($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}
