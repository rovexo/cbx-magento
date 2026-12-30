<?php

namespace Rovexo\Cbx\Model\AccountOrders;

use Psr\Log\LoggerInterface;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Customer\AccountOrders\AccountOrders;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;
use Throwable;

/**
 * Which Magento customers belong to the same ConfigBox buying company as a customer now: ConfigBox's own rule
 * (Rovexo\CbxCore\Customer\AccountOrders\AccountOrders, the members of the company the customer's person works at),
 * so Magento's order pages and the customer area's Orders tab never disagree. Every order of a member counts as the
 * company's (Martin, 2026-12-29).
 *
 * Where ConfigBox cannot answer (not installed yet, a fault), nobody is anybody's colleague.
 */
class Colleagues
{
    /** @var LoggerInterface */
    protected $logger;

    /** @var array<int, int[]> Memo for this request: customer id => the company's customer ids */
    protected $memo = [];

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @return int[] The Magento customers of $customerId's company, $customerId among them; [$customerId] for somebody of
     *               no company, [] for a guest
     */
    public function getCustomerIdsOfCompany(int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }

        if (!isset($this->memo[$customerId])) {
            $this->memo[$customerId] = array_values(array_unique(array_merge([$customerId], $this->read($customerId))));
        }

        return $this->memo[$customerId];
    }

    /**
     * Whether two Magento customers are members of one buying company. False for the same customer: that is not a
     * colleague, and Magento already lets a customer see their own orders.
     */
    public function areColleagues(int $customerId, int $otherCustomerId): bool
    {
        if ($customerId <= 0 || $otherCustomerId <= 0 || $customerId === $otherCustomerId) {
            return false;
        }

        return \in_array($otherCustomerId, $this->getCustomerIdsOfCompany($customerId), true);
    }

    /**
     * @return int[]
     */
    protected function read(int $customerId): array
    {
        try {
            if (!class_exists('KenedoPlatformMagento2', false) || !defined('KENEDO_INIT_DONE')) {
                (new KenedoLoader())->initKenedo();
                \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            }

            return array_map('intval', Cbx::get(AccountOrders::class)->getAccountsSeenByAccount($customerId));
        } catch (Throwable $e) {
            $this->logger->error('ConfigBox: could not read the company of customer ' . $customerId . ': ' . $e->getMessage());

            return [];
        }
    }
}
