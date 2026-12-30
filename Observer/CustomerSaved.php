<?php

namespace Rovexo\Cbx\Observer;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\ComponentBoot;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Customer\Customers;
use Rovexo\CbxCore\Customer\HostAccountSync;

/**
 * A Magento customer saved (Magento's customer screen, the account's own edit page, the API): the name and e-mail
 * address reach ConfigBox's customer record of that account, as Joomla's user plugin hands them over. The billing
 * address follows the account; a delivery address for somebody else keeps its own (HostAccountSync::link()).
 *
 * Only for an account that has a ConfigBox customer already: an account Magento makes gets its record with its
 * first visit, as before. No password goes along: Magento keeps its own.
 */
class CustomerSaved implements ObserverInterface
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
        $customer = $observer->getEvent()->getData('customer_data_object');

        if (!$customer instanceof CustomerInterface || !$customer->getId()) {
            return;
        }

        $id = (int) $customer->getId();

        try {
            if (!$this->boot->ensure('a saved customer account')) {
                return;
            }

            $customerId = Cbx::get(Customers::class)->getIdByHostAccount($id);

            if ($customerId !== null && $customerId !== 0) {
                $this->linkNames($customerId, $id, $customer);
            }
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: the customer record of account ' . $id . ' could not take its new name: ' . $e->getMessage());
        }
    }

    protected function linkNames(int $customerId, int $accountId, CustomerInterface $customer): void
    {
        Cbx::get(HostAccountSync::class)->link($customerId, $accountId, (string) $customer->getFirstname(), (string) $customer->getLastname(), (string) $customer->getEmail());
    }
}
