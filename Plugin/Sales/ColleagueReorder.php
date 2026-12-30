<?php

namespace Rovexo\Cbx\Plugin\Sales;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Helper\Reorder;
use Throwable;

/**
 * No "Reorder" on a colleague's order: the colleague may look at it (ColleagueOrderView), not put its lines into their
 * own cart - Magento would refuse it anyway, so its link would only lead back to the list. On the storefront only; the
 * customer's own orders and the back office are as before.
 */
class ColleagueReorder
{
    /** @var CustomerSession */
    protected $session;

    /** @var OrderRepositoryInterface */
    protected $orders;

    public function __construct(CustomerSession $session, OrderRepositoryInterface $orders)
    {
        $this->session = $session;
        $this->orders = $orders;
    }

    /**
     * @param Reorder $subject
     * @param bool    $result
     * @param mixed   $orderId
     * @return bool
     */
    public function afterCanReorder(Reorder $subject, $result, $orderId)
    {
        if (!$result) {
            return $result;
        }

        try {
            $customerId = (int) $this->session->getCustomerId();
            $owner = (int) $this->orders->get((int) $orderId)->getCustomerId();
        } catch (Throwable) {
            return $result;
        }

        return ($customerId > 0 && $owner > 0 && $owner !== $customerId) ? false : $result;
    }
}
