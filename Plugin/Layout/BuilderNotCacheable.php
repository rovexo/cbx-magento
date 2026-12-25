<?php
namespace Rovexo\Cbx\Plugin\Layout;

use Magento\Framework\View\Layout;
use Rovexo\Cbx\Model\Builder\Presence;

/** No page of an open product builder is cacheable: Magento then sends no-cache headers (Model\Builder\Presence). */
class BuilderNotCacheable
{
    /** @var Presence */
    private $presence;

    public function __construct(Presence $presence)
    {
        $this->presence = $presence;
    }

    public function afterIsCacheable(Layout $subject, $result)
    {
        return $result && !$this->presence->isOpen();
    }
}
