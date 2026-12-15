<?php
namespace Rovexo\Cbx\Block\Account;

use Magento\Customer\Block\Account\SortLink;
use Magento\Framework\App\DefaultPathInterface;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\View\Element\Template\Context;
use Rovexo\Cbx\Model\StaffPages;
use Rovexo\Cbx\Observer\StaffPagesContext;

/**
 * A link to one of ConfigBox's staff pages (argument staff_page: approvals | quote_pricing), in the header's
 * account menu (layout default.xml) and the account navigation (customer_account.xml). Only for a customer
 * with the permission; nothing at all for anybody else.
 */
class StaffPageLink extends SortLink
{
    /** @var StaffPages */
    private $pages;

    /** @var HttpContext */
    private $httpContext;

    public function __construct(
        Context $context,
        DefaultPathInterface $defaultPath,
        StaffPages $pages,
        HttpContext $httpContext,
        array $data = []
    ) {
        parent::__construct($context, $defaultPath, $data);
        $this->pages = $pages;
        $this->httpContext = $httpContext;
    }

    /**
     * @return string
     */
    public function getHref()
    {
        return $this->pages->getUrl((string) $this->getData('staff_page'));
    }

    /**
     * By the page itself: every ConfigBox page has the same Magento route, so core's comparison would take
     * both links for the current one on all of them - and print them without a link.
     *
     * @return bool
     */
    public function isCurrent()
    {
        $views = [StaffPages::APPROVALS => 'approvals', StaffPages::QUOTE_PRICING => 'quotepricing'];

        return $this->getRequest()->getModuleName() === 'configbox'
            && $this->getRequest()->getParam('view') === ($views[(string) $this->getData('staff_page')] ?? null);
    }

    /**
     * @return string
     */
    protected function _toHtml()
    {
        $page = (string) $this->getData('staff_page');

        if (!in_array($page, explode(',', (string) $this->httpContext->getValue(StaffPagesContext::CONTEXT_KEY)), true)) {
            return '';
        }

        try {
            $this->setData('label', $this->pages->getTitle($page));
            return parent::_toHtml();
        } catch (\Throwable $e) {
            $this->_logger->error('ConfigBox: no link to the page "' . $page . '" - ' . $e->getMessage());
            return '';
        }
    }
}
