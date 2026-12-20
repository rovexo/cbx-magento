<?php
namespace Rovexo\Cbx\Model;

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\OrderCustomerExtractor;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Plugin\Customer\WithoutWelcomeMail;

/**
 * The account a guest gets with an order that has a ConfigBox product in it. Nobody is signed in by it.
 *
 * Magento makes the customer from the order, and the order becomes theirs. With all its addresses: Magento's own
 * OrderCustomerManagementInterface::create() keeps only those marked "save in address book", a choice the checkout
 * never offers a guest and does not send for a billing address that is the shipping address. An e-mail address that
 * has an account already is left alone: no mail, nothing attached. Never fatal: the order is placed.
 *
 * The one mail they get is ConfigBox's (ConfigboxGuestAccount::sendMailOfAccount()): the address they sign in with and
 * a link to choose a password. Magento's welcome mail is kept back, its link runs out.
 *
 * Extension point: the event `rovexo_cbx_guest_order_account_before` (order, transport) - an observer that sets
 * `create` to false in the transport object leaves the order a guest's.
 */
class SilentAccount
{
    /** @var OrderCustomerExtractor */
    protected $extractor;
    /** @var AccountManagementInterface */
    protected $accounts;
    /** @var OrderRepositoryInterface */
    protected $orders;
    /** @var CustomerRepositoryInterface */
    protected $customers;
    /** @var StoreManagerInterface */
    protected $stores;
    /** @var ManagerInterface */
    protected $events;
    /** @var ComponentBoot */
    protected $boot;
    /** @var LoggerInterface */
    protected $logger;

    public function __construct(
        OrderCustomerExtractor $extractor,
        AccountManagementInterface $accounts,
        OrderRepositoryInterface $orders,
        CustomerRepositoryInterface $customers,
        StoreManagerInterface $stores,
        ManagerInterface $events,
        ComponentBoot $boot,
        LoggerInterface $logger
    ) {
        $this->extractor = $extractor;
        $this->accounts = $accounts;
        $this->orders = $orders;
        $this->customers = $customers;
        $this->stores = $stores;
        $this->events = $events;
        $this->boot = $boot;
        $this->logger = $logger;
    }

    /**
     * @param Order $order An order just placed
     * @return int The new customer's id, 0 where none was made
     */
    public function forOrder(Order $order): int
    {
        try {
            if (!$order->getId() || $order->getCustomerId() || !$order->getCustomerEmail() || !$this->hasConfiguredItem($order)) {
                return 0;
            }

            $websiteId = (int) $this->stores->getStore($order->getStoreId())->getWebsiteId();
            if ($this->hasAccount((string) $order->getCustomerEmail(), $websiteId)) {
                return 0;
            }

            $transport = new DataObject(['create' => true]);
            $this->events->dispatch('rovexo_cbx_guest_order_account_before', ['order' => $order, 'transport' => $transport]);
            if (!$transport->getData('create')) {
                return 0;
            }

            // Without ConfigBox there is no mail with the way in, so no account either
            if (!$this->boot->ensure('the account of a guest order') || !class_exists('ConfigboxGuestAccount')) {
                return 0;
            }

            $customer = WithoutWelcomeMail::during(function () use ($order) {
                return $this->accounts->createAccount($this->extractor->extract((int) $order->getId()));
            });

            $stored = $this->orders->get((int) $order->getId());
            $stored->setCustomerId($customer->getId());
            $stored->setCustomerIsGuest(0);
            $this->orders->save($stored);

            // The one the checkout goes on with: whoever saves it later must not undo it.
            $order->setCustomerId($customer->getId());
            $order->setCustomerIsGuest(0);

            $this->confirm((int) $customer->getId());
            $this->giveAccess($customer, $order);

            return (int) $customer->getId();
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: no account was made for the guest order ' . $order->getIncrementId() . ': ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * The ConfigBox customer behind the new account, and the mail. A record of its own, not the visitor's: they stay a
     * visitor in this browser.
     */
    protected function giveAccess(CustomerInterface $customer, Order $order): void
    {
        $platformUserId = (int) $customer->getId();
        $cbUserId = (int) \ConfigboxUserHelper::getUserIdByPlatformUserId($platformUserId);

        if (!$cbUserId) {
            $cbUserId = (int) \ConfigboxUserHelper::createNewUser();
            \ConfigboxUserHelper::linkUserToPlatformUser(
                $cbUserId,
                $platformUserId,
                (string) $customer->getFirstname(),
                (string) $customer->getLastname(),
                (string) $customer->getEmail()
            );
            // As for every other account that is made (ConfigboxGuestAccount::register()): webhooks listen
            \KenedoObserver::triggerEvent('onCustomerRegistration', [\ConfigboxUserHelper::getUser($cbUserId, null, false)]);
        }

        $locale = (string) $this->stores->getStore($order->getStoreId())->getConfig('general/locale/code');

        \ConfigboxGuestAccount::recordAccount($cbUserId, $platformUserId, 'magento_order', str_replace('_', '-', $locale));
        \ConfigboxGuestAccount::sendMailOfAccount($cbUserId);
    }

    /**
     * Where the store wants addresses confirmed, Magento marks the new account unconfirmed, and choosing a
     * password does not change that. An account without a password can only be entered through a link sent to its
     * address, which is the same proof.
     *
     * @param int $customerId A customer just made without a password
     * @return void
     */
    public function confirm(int $customerId): void
    {
        $customer = $this->customers->getById($customerId);

        if ($customer->getConfirmation()) {
            $customer->setConfirmation(null);
            $this->customers->save($customer);
        }
    }

    /**
     * Not AccountManagementInterface::isEmailAvailable(): that one answers yes for every address unless the store
     * lets the checkout tell who has an account.
     */
    protected function hasAccount(string $email, int $websiteId): bool
    {
        try {
            return $this->customers->get($email, $websiteId) instanceof CustomerInterface;
        } catch (NoSuchEntityException $e) {
            return false;
        }
    }

    protected function hasConfiguredItem(Order $order): bool
    {
        foreach ($order->getAllVisibleItems() as $item) {
            foreach (($item->getProductOptions()['options'] ?? []) as $option) {
                if (is_array($option) && ($option['option_type'] ?? '') === 'configbox') {
                    return true;
                }
            }
        }

        return false;
    }
}
