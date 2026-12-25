<?php

namespace Rovexo\Cbx\Block\Storefront;

use Magento\Framework\View\Element\AbstractBlock;

/**
 * Tells ConfigBox's skip link (AMD configbox/a11y) that the page has one already: Magento's own "Skip to Content"
 * (Magento_Theme's block skip_to_content, to #contentarea). Without the mark a ConfigBox page started with two
 * skip links, one after the other.
 *
 * The mark is printed only while the theme still renders skip_to_content - a theme that removes it gets ConfigBox's
 * link back. A store that prefers ConfigBox's link (it leads to the ConfigBox view itself) removes this block:
 * <referenceBlock name="rovexo-cbx-host-skip-link" remove="true"/>.
 */
class HostSkipLink extends AbstractBlock
{
    /**
     * @return string
     */
    protected function _toHtml()
    {
        return $this->hostHasSkipLink() ? '<span hidden data-cb-no-skip-link></span>' : '';
    }

    /**
     * @return bool
     */
    protected function hostHasSkipLink()
    {
        $layout = $this->getLayout();

        return $layout !== null && $layout->getBlock('skip_to_content') !== false;
    }
}
