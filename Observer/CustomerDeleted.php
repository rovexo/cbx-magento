<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\ComponentBoot;

/**
 * customer_delete_commit_after: Magento deleted a customer account (the admin grid, the customer's edit page, the API).
 * ConfigBox's customer record goes with it, and nothing else (ConfigboxUserHelper::deleteUser(), as on Joomla and
 * WordPress): orders, quotes, addresses and conversations stay, and in the back office the admin is told what ConfigBox
 * still keeps and where "Anonymise on a deletion request" is. Anonymising is the admin's deliberate step on that record,
 * never a side effect of deleting an account. Never fatal: the account is deleted already.
 */
class CustomerDeleted implements ObserverInterface
{
    /** @var ComponentBoot */
    protected $boot;
    /** @var LoggerInterface */
    protected $logger;

    public function __construct(ComponentBoot $boot, LoggerInterface $logger)
    {
        $this->boot = $boot;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        $customer = $observer->getEvent()->getData('customer');
        $id = $customer ? (int) $customer->getId() : 0;
        if (!$id) {
            return;
        }
        try {
            if ($this->boot->ensure('a deleted customer account')) {
                \ConfigboxUserHelper::deleteUser(['id' => $id]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: the customer record of deleted account ' . $id . ' could not be removed: ' . $e->getMessage());
        }
    }
}
