<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\ComponentBoot;

/**
 * Somebody set a new password with the link of "Forgot your password": where ConfigBox made their account on the way,
 * the address is confirmed and ConfigBox's own link ends (ConfigboxGuestAccount::confirm(), which leaves every other
 * account alone). Never fatal: the password is set.
 */
class SilentAccountConfirmed
{
    /** @var CustomerRepositoryInterface */
    protected $customers;
    /** @var ComponentBoot */
    protected $boot;
    /** @var LoggerInterface */
    protected $logger;

    public function __construct(CustomerRepositoryInterface $customers, ComponentBoot $boot, LoggerInterface $logger)
    {
        $this->customers = $customers;
        $this->boot = $boot;
        $this->logger = $logger;
    }

    /**
     * @param AccountManagementInterface $subject
     * @param bool $result
     * @param string $email
     * @return bool
     */
    public function afterResetPassword(AccountManagementInterface $subject, $result, $email = '')
    {
        try {
            if ($result && $email && $this->boot->ensure('the confirmation of an account made on the way')
                && class_exists('ConfigboxGuestAccount')) {
                \ConfigboxGuestAccount::confirm((int) $this->customers->get((string) $email)->getId());
            }
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: an account made on the way could not be marked as confirmed: ' . $e->getMessage());
        }

        return $result;
    }
}
