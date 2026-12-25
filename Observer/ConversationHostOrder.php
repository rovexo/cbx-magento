<?php

namespace Rovexo\Cbx\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\ComponentBoot;

/**
 * Links a Magento order to the conversations with the ConfigBox assistant its configured lines came from, and keeps
 * that link in step with the order (ConfigboxChatOutcomeHelper::noteHostOrder() and its kin).
 *
 *   sales_model_service_quote_submit_success  the order is placed: its ConfigBox lines (cart positions) are linked
 *   sales_order_save_commit_after              a linked order changed: cancelled takes the link away; waiting for
 *                                              its online payment (pending payment, payment review) keeps it uncounted
 *   sales_order_delete_after                   a linked order was deleted: the link goes
 *
 * An order without ConfigBox lines, or one that no conversation is linked to, costs one query and does not start
 * ConfigBox. Never fatal: the store's orders matter more than the record of where they came from.
 */
class ConversationHostOrder implements ObserverInterface
{
    /** @var ResourceConnection */
    protected $resource;
    /** @var ComponentBoot */
    protected $boot;
    /** @var LoggerInterface */
    protected $logger;

    public function __construct(ResourceConnection $resource, ComponentBoot $boot, LoggerInterface $logger)
    {
        $this->resource = $resource;
        $this->boot = $boot;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        $event = $observer->getEvent();
        $order = $event->getData('order');

        if (!$order instanceof Order || (string) $order->getIncrementId() === '') {
            return;
        }

        $number = (string) $order->getIncrementId();

        try {
            if ($event->getName() === 'sales_model_service_quote_submit_success') {
                $quote = $event->getData('quote');
                $positionIds = $quote instanceof Quote ? $this->positionIdsOf($quote) : [];
                if ($positionIds && $this->boot->ensure('the link of order ' . $number . ' to its conversations, not made')) {
                    \ConfigboxChatOutcomeHelper::noteHostOrder($number, $positionIds, $this->awaitsPayment($order));
                }
                return;
            }

            if (!$this->isLinked($number) || !$this->boot->ensure('the link of order ' . $number . ' to its conversations, not updated')) {
                return;
            }

            if ($event->getName() === 'sales_order_delete_after' || (string) $order->getState() === Order::STATE_CANCELED) {
                \ConfigboxChatOutcomeHelper::forgetHostOrder($number);
            } else {
                \ConfigboxChatOutcomeHelper::setHostOrderAwaitingPayment($number, $this->awaitsPayment($order));
            }
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: the link of order ' . $number . ' to its conversations: ' . $e->getMessage());
        }
    }

    /**
     * @param Order $order
     * @return bool The shop still waits for the order's online payment
     */
    protected function awaitsPayment(Order $order): bool
    {
        return in_array((string) $order->getState(), [Order::STATE_PENDING_PAYMENT, Order::STATE_PAYMENT_REVIEW], true);
    }

    /**
     * @param Quote $quote
     * @return int[] The ConfigBox lines (cart positions) of the quote's items
     */
    protected function positionIdsOf(Quote $quote): array
    {
        $ids = [];

        foreach ($quote->getAllItems() as $item) {
            $optionIds = $item->getOptionByCode('option_ids');
            foreach (explode(',', $optionIds ? (string) $optionIds->getValue() : '') as $optionId) {
                $stored = $item->getOptionByCode('option_' . $optionId);
                $value = $stored ? (string) $stored->getValue() : '';
                // Only a ConfigBox option stores this; other options are not decoded.
                if (strpos($value, '"position_id"') === false) {
                    continue;
                }
                $configInfo = json_decode($value, true);
                if (is_array($configInfo) && !empty($configInfo['position_id'])) {
                    $ids[] = (int) $configInfo['position_id'];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param string $number
     * @return bool False as well where the table or the column is not there (before migration 3.8.540)
     */
    protected function isLinked(string $number): bool
    {
        try {
            $connection = $this->resource->getConnection();
            return (bool) $connection->fetchOne(
                $connection->select()
                    ->from($this->resource->getTableName('configbox_chat_conversation_documents'), 'id')
                    ->where('host_order_ref = ?', $number)
                    ->limit(1)
            );
        } catch (\Throwable $e) {
            return false;
        }
    }
}
