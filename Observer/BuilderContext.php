<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\Builder\Presence;

/** Keeps the product builder in Magento's HTTP context, so its pages have a page cache key of their own (Model\Builder\Presence). */
class BuilderContext implements ObserverInterface
{
    /** @var Presence */
    private $presence;

    public function __construct(Presence $presence)
    {
        $this->presence = $presence;
    }

    public function execute(Observer $observer)
    {
        $this->presence->updateContext();
    }
}
