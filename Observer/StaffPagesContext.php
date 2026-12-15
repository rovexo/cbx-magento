<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\StaffPages;

/**
 * Puts the staff pages a customer may open into Magento's HTTP context: the header with their links is part
 * of every cached page, so the page cache has to keep those pages apart from everybody else's (as
 * PricesOnRequestContext does for prices). The links read it from there too - on a cacheable page Magento
 * empties the customer session before the blocks are rendered.
 */
class StaffPagesContext implements ObserverInterface
{
    const CONTEXT_KEY = 'cbx_staff_pages';

    /** @var StaffPages */
    private $pages;

    /** @var HttpContext */
    private $httpContext;

    public function __construct(StaffPages $pages, HttpContext $httpContext)
    {
        $this->pages = $pages;
        $this->httpContext = $httpContext;
    }

    public function execute(Observer $observer)
    {
        $this->httpContext->setValue(self::CONTEXT_KEY, implode(',', $this->pages->forCurrentCustomer()), '');
    }
}
