<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KLog;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Rovexo\Cbx\Model\HostOrder\SeedOrderPlacer;
use Rovexo\Cbx\Model\SampleData\CatalogTwin;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Framework\Platform\HostUsers;
use Rovexo\CbxCore\Framework\Platform\SampleData;
use Throwable;

/**
 * The sample data (configbox:sampledata:seed) on Magento: each catalogue product gets its Magento product, demo people are
 * found among the customers and the admin users, and a seeded quote can become a Magento order.
 */
class MagentoSampleData implements SampleData
{
    /**
     * A store in developer mode is a dev site.
     */
    public function isDemoSite(): bool
    {
        try {
            return ObjectManager::getInstance()->get(State::class)->getMode() === State::MODE_DEVELOPER;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * A catalogue product exists: it gets its Magento product (Model\SampleData\CatalogTwin: found by its mapping or SKU,
     * else made with the ConfigBox option, the mapping, names per store view and URL rewrites). For new and found products.
     */
    public function afterProduct(int $productId, string $sku, array $entry, bool $isNew): void
    {
        $lists = isset($entry['lists']) && is_array($entry['lists']) ? $entry['lists'] : [];
        $line = ObjectManager::getInstance()->get(CatalogTwin::class)
            ->ensure($productId, $sku, (string) ($entry['title'] ?? ''), $isNew, in_array('products', $lists, true));
        KLog::log('Sample data: ' . $line, 'debug');
    }

    /**
     * Nothing on Magento: the catalogue's products got their Magento products one by one, in afterProduct().
     */
    public function afterCatalog(array $productIds, array $listIds, string $layer): void
    {
    }

    /**
     * Done: the cached storefront pages would still show the store before it.
     */
    public function afterSeed(array $report): void
    {
        try {
            $types = ObjectManager::getInstance()->get(TypeListInterface::class);
            foreach (['full_page', 'block_html', 'collections'] as $type) {
                $types->cleanType($type);
            }
        } catch (Throwable $e) {
            KLog::log('Sample data: could not clean the page caches: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * A shop customer first (customers and admin users are separate tables on Magento), else an admin user: the regional
     * sales managers of docs/testing/accounts.md work in the back office. 0 for nobody.
     */
    public function findPlatformUserId(string $email): ?int
    {
        $customerId = Cbx::get(HostUsers::class)->getUserIdByUsername($email);

        if ($customerId > 0) {
            return $customerId;
        }

        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()->from($resource->getTableName('admin_user'), 'user_id')->where('email = ?', $email)->order('user_id')->limit(1)
        );
    }

    /**
     * Moves a demo person's Magento customer account to a new address, which is also the login. An account already on the
     * new address is a success; false when the account does not exist or another account of its website has the address.
     */
    public function changeUserEmail(int $platformUserId, string $oldEmail, string $newEmail): ?bool
    {
        $repository = ObjectManager::getInstance()->get(CustomerRepositoryInterface::class);
        $newEmail = trim($newEmail);

        try {
            $customer = $repository->getById($platformUserId);
        } catch (NoSuchEntityException $e) {
            return false;
        }

        if (strcasecmp((string) $customer->getEmail(), $newEmail) === 0) {
            return true;
        }

        try {
            $taken = $repository->get($newEmail, (int) $customer->getWebsiteId());
            if ((int) $taken->getId() !== (int) $customer->getId()) {
                return false;
            }
        } catch (NoSuchEntityException $e) {
            // The address is free
        }

        try {
            $customer->setEmail($newEmail);
            $repository->save($customer);
        } catch (\Exception $e) {
            KLog::log('Sample data: the e-mail of Magento customer ' . $platformUserId . ' could not be changed: ' . $e->getMessage(), 'error');

            return false;
        }

        return true;
    }

    public function canCreateHostOrder(): bool
    {
        return true;
    }

    /**
     * A Magento order for a seeded quote, worked on as far as $status says, dated $date (UTC). Sends no mails. Answers
     * ConfigBox's order (the mirror); 0 when none could be placed.
     */
    public function createHostOrder(int $quoteId, string $status, bool $isPaid, string $date): int
    {
        return (int) ObjectManager::getInstance()->get(SeedOrderPlacer::class)->seed($quoteId, $status, $isPaid, $date);
    }
}
