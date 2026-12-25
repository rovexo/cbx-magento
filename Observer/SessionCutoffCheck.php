<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\Customer\SessionCutoff;

/** controller_action_predispatch: a session that signed in before a new password is signed out (Model\Customer\SessionCutoff). */
class SessionCutoffCheck implements ObserverInterface
{
    /** @var SessionCutoff */
    protected $cutoff;

    public function __construct(SessionCutoff $cutoff)
    {
        $this->cutoff = $cutoff;
    }

    public function execute(Observer $observer)
    {
        if (!$this->cutoff->enforce()) {
            return;
        }

        // Signed out now, but Magento's account pages checked the sign-in before this event and would show the
        // page anyway: the request goes no further, and the browser asks again, signed out.
        $action = $observer->getEvent()->getData('controller_action');
        $request = $observer->getEvent()->getData('request');
        if ($action && $request && method_exists($action, 'getActionFlag') && method_exists($action, 'getResponse')) {
            $action->getActionFlag()->set('', \Magento\Framework\App\ActionInterface::FLAG_NO_DISPATCH, true);
            $isPage = $request->isGet() && !$request->isAjax();
            $action->getResponse()->setRedirect($isPage ? $request->getUriString() : $request->getDistroBaseUrl());
        }
    }
}
