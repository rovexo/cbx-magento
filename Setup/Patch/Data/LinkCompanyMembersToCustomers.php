<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Framework\Setup\Patch\DataPatchInterface;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\AccountOrders\MemberAccounts;
use Throwable;

/**
 * Once, on the upgrade that brings the shop's orders into the customer area: ties the members of ConfigBox company
 * accounts to their Magento customer where that is certain (Model\AccountOrders\MemberAccounts). What is left is
 * logged; `bin/magento configbox:company-members:link` lists it again.
 */
class LinkCompanyMembersToCustomers implements DataPatchInterface
{
    /** @var MemberAccounts */
    protected $members;

    /** @var LoggerInterface */
    protected $logger;

    public function __construct(MemberAccounts $members, LoggerInterface $logger)
    {
        $this->members = $members;
        $this->logger = $logger;
    }

    public function apply()
    {
        try {
            $report = $this->members->link(true);
        } catch (Throwable $e) {
            // ConfigBox's tables not there yet (a first install): nobody to tie
            $this->logger->warning('ConfigBox: company members were not tied to customers: ' . $e->getMessage());
            return $this;
        }

        $left = array_values(array_filter($report, static fn (array $row): bool => $row['outcome'] !== MemberAccounts::LINKED));
        if ($left) {
            $this->logger->info('ConfigBox: ' . \count($left) . ' member(s) of company accounts have no Magento customer; see bin/magento configbox:company-members:link');
        }

        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
