<?php

namespace Rovexo\Cbx\Observer;

use Magento\Customer\Model\Visitor;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Session\Generic;
use Magento\Framework\Stdlib\DateTime;
use Psr\Log\LoggerInterface;

/**
 * Notes in the session which customer signed in, at the moment of the sign-in.
 *
 * After a new password Magento ends a session only if its visitor data names the customer
 * (Magento\Customer\Model\Session\Validators\CutoffValidator). Magento writes that name after the action, on
 * controller_action_postdispatch. ConfigBox's data calls end the request before that, so a session that
 * signed in through ConfigBox stayed signed in after the password was changed on another device.
 */
class BindCustomerToSession implements ObserverInterface
{
    /**
     * @var Visitor
     */
    protected $visitor;

    /**
     * @var Generic
     */
    protected $session;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    public function __construct(
        Visitor $visitor,
        Generic $session,
        LoggerInterface $logger
    ) {
        $this->visitor = $visitor;
        $this->session = $session;
        $this->logger = $logger;
    }

    /**
     * @param Observer $observer customer_data_object_login, with the customer's data object
     * @return void
     */
    public function execute(Observer $observer)
    {
        $customer = $observer->getEvent()->getData('customer');

        // Without an id, Magento's own observer saves the visitor and the session's data itself.
        if (!$customer || !$customer->getId() || !$this->visitor->getId()) {
            return;
        }

        try {
            $this->visitor->setData('do_customer_login', true);
            $this->visitor->setData('customer_id', $customer->getId());
            // Magento compares this time with the password change. The visitor can be older than the change:
            // without the new time, a customer who signs in again would be signed out at once.
            $this->visitor->setData('created_at', (new \DateTime())->format(DateTime::DATETIME_PHP_FORMAT));
            $this->visitor->save();
            $this->session->setVisitorData($this->visitor->getData());
        } catch (\Exception $e) {
            // The sign-in itself goes on.
            $this->logger->critical($e);
        }
    }
}
