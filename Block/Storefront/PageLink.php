<?php
namespace Rovexo\Cbx\Block\Storefront;

use Magento\Customer\Block\Account\SortLink;
use Magento\Framework\App\DefaultPathInterface;
use Magento\Framework\View\Element\Template\Context;
use Rovexo\Cbx\Model\StorefrontPages;

/**
 * A link to one of ConfigBox's public storefront pages (argument page: dealer_locator | partner_area |
 * customer_area | partner_request | customer_request) in the store's header or footer (layout default.xml).
 * Nothing while the store has the page's feature switched off.
 */
class PageLink extends SortLink
{
    /** @var StorefrontPages */
    private $pages;

    public function __construct(
        Context $context,
        DefaultPathInterface $defaultPath,
        StorefrontPages $pages,
        array $data = []
    ) {
        parent::__construct($context, $defaultPath, $data);
        $this->pages = $pages;
    }

    /**
     * @return string
     */
    public function getHref()
    {
        return $this->pages->getUrl((string) $this->getData('page'));
    }

    /**
     * By the page itself: every ConfigBox page has the same Magento route, so the route alone cannot tell.
     *
     * @return bool
     */
    public function isCurrent()
    {
        return $this->getRequest()->getModuleName() === 'configbox'
            && $this->getRequest()->getParam('view') === (StorefrontPages::VIEWS[(string) $this->getData('page')] ?? null);
    }

    /**
     * @return string
     */
    protected function _toHtml()
    {
        $page = (string) $this->getData('page');

        try {
            if (!$this->pages->isAvailable($page)) {
                return '';
            }
            if (!$this->getData('label')) {
                $this->setData('label', $this->pages->getTitle($page));
            }
            return parent::_toHtml();
        } catch (\Throwable $e) {
            $this->_logger->error('ConfigBox: no link to the page "' . $page . '" - ' . $e->getMessage());
            return '';
        }
    }
}
