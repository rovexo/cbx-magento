<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Tells ConfigBox when a customer's password was set (Rovexo\CbxCore\Customer\AccountSecurity\Help\PasswordChanges):
 * a request for help with the sign-in a few hours later may come from somebody who took over the mailbox, and whoever
 * answers it is told. Every way Magento sets a customer's password ends in one of these: the reset with a mailed link
 * (Magento's form sends no address, so the customer is found by the link's token first), and the change with the
 * old password. ConfigBox's own ways go through the reset as well (KenedoPlatformMagento2::changeUserPassword()).
 *
 * The password is set either way: when ConfigBox cannot note it, that is logged.
 */
class PasswordChangeNoted
{
    /** @var ResourceConnection */
    protected $resource;

    /** @var LoggerInterface */
    protected $logger;

    /** @var CustomerRepositoryInterface */
    protected $customers;

    public function __construct(ResourceConnection $resource, LoggerInterface $logger, ?CustomerRepositoryInterface $customers = null)
    {
        $this->resource = $resource;
        $this->logger = $logger;
        $this->customers = $customers ?: ObjectManager::getInstance()->get(CustomerRepositoryInterface::class);
    }

    /**
     * @param AccountManagementInterface $subject
     * @param callable $proceed
     * @param string|null $email
     * @param string $resetToken
     * @param string $newPassword
     * @return bool
     */
    public function aroundResetPassword(AccountManagementInterface $subject, callable $proceed, $email, $resetToken, $newPassword)
    {
        // Before: the reset clears the token
        $ids = $this->findCustomers($email, $resetToken);
        $result = $proceed($email, $resetToken, $newPassword);

        if ($result) {
            $this->note($ids);
        }

        return $result;
    }

    /**
     * @param AccountManagementInterface $subject
     * @param bool $result
     * @param string $email
     * @return bool
     */
    public function afterChangePassword(AccountManagementInterface $subject, $result, $email)
    {
        if ($result) {
            $this->note($this->findCustomers($email, ''));
        }
        return $result;
    }

    /**
     * @param AccountManagementInterface $subject
     * @param bool $result
     * @param int $customerId
     * @return bool
     */
    public function afterChangePasswordById(AccountManagementInterface $subject, $result, $customerId)
    {
        if ($result) {
            $this->note([(int) $customerId]);
        }
        return $result;
    }

    /**
     * @param string|null $email
     * @param string $resetToken
     * @return int[]
     */
    protected function findCustomers($email, $resetToken)
    {
        try {
            // The address when there is one, looked up as resetPassword() and changePassword() look it up: in the
            // website of the request where accounts are shared per website, so one address on two websites is
            // the right customer. Magento 2.4.9 requires the address for a reset and stores the link's token
            // encrypted (rp_token "0:3:..."), so the token as given matches no row.
            if ((string) $email !== '') {
                try {
                    return [(int) $this->customers->get((string) $email)->getId()];
                } catch (NoSuchEntityException $e) {
                    return [];
                }
            }
            // Only a reset without an address (older Magento) is found by its token.
            if ((string) $resetToken === '') {
                return [];
            }
            $connection = $this->resource->getConnection();
            $select = $connection->select()->from($this->resource->getTableName('customer_entity'), ['entity_id'])
                ->where('rp_token = ?', (string) $resetToken);
            return array_map('intval', $connection->fetchCol($select));
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: could not find the customer of a new password: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param int[] $customerIds
     */
    protected function note(array $customerIds)
    {
        if (!$customerIds) {
            return;
        }

        try {
            if (!class_exists('KenedoPlatformMagento2', false) || !defined('KENEDO_INIT_DONE')) {
                (new KenedoLoader())->initKenedo();
                \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            }
            $changes = \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Customer\AccountSecurity\Help\PasswordChanges::class);
            foreach ($customerIds as $customerId) {
                $changes->note($customerId);
            }
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: could not note the new password of customer ' . implode(', ', $customerIds) . ': ' . $e->getMessage());
        }
    }
}
