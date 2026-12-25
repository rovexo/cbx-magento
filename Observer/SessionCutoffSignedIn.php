<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\Customer\SessionCutoff;

/** customer_login: the session records when it signed in (Model\Customer\SessionCutoff). */
class SessionCutoffSignedIn implements ObserverInterface
{
    /** @var SessionCutoff */
    protected $cutoff;

    public function __construct(SessionCutoff $cutoff)
    {
        $this->cutoff = $cutoff;
    }

    public function execute(Observer $observer)
    {
        $this->cutoff->markSignedIn();
    }
}
