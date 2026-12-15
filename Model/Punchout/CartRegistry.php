<?php
namespace Rovexo\Cbx\Model\Punchout;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Area;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Psr\Log\LoggerInterface;

/**
 * Which Magento carts belong to a PunchOut session (SessionCart). Several people shop on one customer
 * account at the same time, each with an active cart of their own, and one who leaves in the middle leaves
 * an active cart behind - while Magento takes a customer's newest active cart for theirs.
 *
 * Read from the database and the customer session only, so it works without ConfigBox being there.
 */
class CartRegistry
{
    /** Key in the customer session: the cart of the PunchOut session this browser is in */
    const SESSION_KEY = 'configbox_punchout_cart_id';

    /** @var ResourceConnection */
    private $resource;

    /** @var CustomerSession */
    private $customerSession;

    /** @var State */
    private $state;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(ResourceConnection $resource, CustomerSession $customerSession, State $state, LoggerInterface $logger)
    {
        $this->resource = $resource;
        $this->customerSession = $customerSession;
        $this->state = $state;
        $this->logger = $logger;
    }

    /**
     * @param int $customerId
     * @return int[] The customer's active carts that are a PunchOut session's
     */
    public function activeCartsOf(int $customerId): array
    {
        $select = $this->resource->getConnection('checkout')->select()
            ->from($this->resource->getTableName('quote', 'checkout'), 'entity_id')
            ->where('customer_id = ?', $customerId)
            ->where('is_active = 1');

        return $this->punchoutCartsAmong($this->resource->getConnection('checkout')->fetchCol($select));
    }

    /**
     * @param int $cartId
     * @return bool
     */
    public function isPunchoutCart(int $cartId): bool
    {
        return $cartId > 0 && $this->punchoutCartsAmong([$cartId]) !== [];
    }

    /**
     * @param array $cartIds
     * @return int[] Never fatal: none where the table is not there (Commerce not set up, an update to run)
     */
    private function punchoutCartsAmong(array $cartIds): array
    {
        if (!$cartIds) {
            return [];
        }

        try {
            $connection = $this->resource->getConnection();
            $select = $connection->select()
                ->from($this->resource->getTableName('cbx_punchout_session'), 'host_cart_id')
                ->where('host_cart_id IN (?)', array_map('intval', $cartIds));
            return array_map('intval', $connection->fetchCol($select));
        } catch (\Throwable $e) {
            $this->logger->warning('ConfigBox: could not read which carts are PunchOut carts: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return int The cart of the PunchOut session this browser is in, 0 for none
     */
    public function current(): int
    {
        try {
            $area = $this->state->getAreaCode();
        } catch (\Throwable $e) {
            return 0;
        }

        // Elsewhere (admin, console, cron) there is no customer's browser to ask.
        if (!in_array($area, [Area::AREA_FRONTEND, Area::AREA_WEBAPI_REST, Area::AREA_GRAPHQL], true)) {
            return 0;
        }

        return $this->customerSession->isLoggedIn() ? (int) $this->customerSession->getData(self::SESSION_KEY) : 0;
    }

    /**
     * @param int $cartId 0 when the session is over
     * @return void
     */
    public function setCurrent(int $cartId)
    {
        $this->customerSession->setData(self::SESSION_KEY, $cartId ?: null);
    }
}
