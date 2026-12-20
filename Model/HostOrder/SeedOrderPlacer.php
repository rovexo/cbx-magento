<?php

namespace Rovexo\Cbx\Model\HostOrder;

use KenedoPlatform;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\DB\Transaction;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\ShipmentFactory;
use Magento\Sales\Model\Service\InvoiceService;
use Throwable;

/**
 * Demo orders for the shared sample data (KenedoPlatformMagento2::createHostOrderForSeed()): a quote
 * becomes a Magento order that looks like one staff worked on - invoiced, shipped or cancelled, at a date
 * in the past. Built like an agent's order, with two differences: it does not need the agents' or
 * purchase order settings, and nobody gets a mail about it.
 */
class SeedOrderPlacer extends AgentOrderPlacer
{
    /** @var bool Read by Observer\SeedOrderWithoutMail while a seeded order is placed */
    public static $placing = false;

    /**
     * @param int    $quoteId
     * @param string $status pending | confirmed | shipped | completed | cancelled
     * @param bool   $paid
     * @param string $date Y-m-d H:i:s, UTC
     *
     * @return int|null The ConfigBox order, null if there is no such quote
     *
     * @throws Throwable why Magento could not place it (also in the error log)
     */
    public function seed($quoteId, $status, $paid, $date)
    {
        $db = KenedoPlatform::getDb();
        $db->setQuery("SELECT * FROM `#__cbx_quote` WHERE `id` = " . (int) $quoteId);
        $quote = $db->loadObject();

        if (!$quote) {
            return null;
        }

        self::$placing = true;

        try {
            $orderId = (int) $this->place((int) $quoteId, $this->personWithAccount($quote));
            $db->setQuery("SELECT `host_order_ref` FROM `#__cbx_order` WHERE `id` = " . $orderId);
            $number = (string) $db->loadResult();

            $this->process($number, (string) $status, (bool) $paid);
            $this->mirrorSync->syncNumber($number);
            $this->backdate($number, $orderId, (string) $date);

            return $orderId;
        } catch (Throwable $e) {
            \KLog::log('Sample data: quote ' . (int) $quoteId . ' did not become a Magento order: ' . $e->getMessage(), 'error');

            // The seeder prints the reason and tries the same quote again on its next run
            throw $e;
        } finally {
            self::$placing = false;
        }
    }

    /**
     * Who the order is placed as: the customer, or - a sales partner's customer has no shop account - the
     * partner's person who wrote the quote.
     *
     * @param object $quote
     * @return int
     */
    private function personWithAccount($quote)
    {
        $db = KenedoPlatform::getDb();

        foreach ([$quote->customer_party_id, $quote->author_party_id, $quote->created_by_party_id] as $partyId) {
            $db->setQuery("SELECT `platform_user_id` FROM `#__cbx_party` WHERE `id` = " . (int) $partyId);
            if ((int) $db->loadResult()) {
                return (int) $partyId;
            }
        }

        return (int) $quote->customer_party_id;
    }

    /**
     * The made-up people have no phone number, and Magento takes no address without one: the store's.
     */
    protected function partyPhone($quote)
    {
        return parent::partyPhone($quote) ?: ((string) $this->storeManager->getStore()->getConfig('general/store_information/phone') ?: '+43 732 000 000');
    }

    /**
     * What staff would have done with the order by now.
     *
     * @param string $number
     * @param string $status
     * @param bool   $paid
     */
    private function process($number, $status, $paid)
    {
        $om = ObjectManager::getInstance();
        $order = $this->findMagentoOrder($number);

        if ($status === 'cancelled') {
            $om->get(OrderManagementInterface::class)->cancel((int) $order->getId());
            return;
        }

        if ($paid) {
            $invoice = $om->get(InvoiceService::class)->prepareInvoice($order);
            $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE);
            $invoice->register();
            $order->setIsInProcess(true);
            $om->create(Transaction::class)->addObject($invoice)->addObject($order)->save();
        }

        if ($status === 'shipped' || $status === 'completed') {
            $items = [];
            foreach ($order->getAllItems() as $item) {
                $items[$item->getId()] = $item->getQtyToShip();
            }
            $tracks = [['carrier_code' => 'custom', 'title' => 'Demo carrier', 'number' => 'DEMO-' . $number]];
            $shipment = $om->get(ShipmentFactory::class)->create($order, $items, $tracks);
            $shipment->register();
            $order->setIsInProcess(true);
            $om->create(Transaction::class)->addObject($shipment)->addObject($order)->save();
        }

        // Magento takes an order further by itself only once it is invoiced: one on account is moved by hand.
        // It is never complete there before it is paid (Magento would close it), only in ConfigBox.
        if (in_array($status, ['confirmed', 'shipped', 'completed'], true) && (string) $order->getState() === Order::STATE_NEW) {
            $order->setState(Order::STATE_PROCESSING)->setStatus($order->getConfig()->getStateDefaultStatus(Order::STATE_PROCESSING));
            $this->orderRepository->save($order);
        }
        if ($status === 'completed' && !$paid) {
            \ConfigboxHostOrderMirror::follow($number, ['status' => 'completed']);
        }
    }

    /**
     * @param string $number
     * @param int    $orderId
     * @param string $date
     */
    private function backdate($number, $orderId, $date)
    {
        $at = \DateTime::createFromFormat('Y-m-d H:i:s', $date, new \DateTimeZone('UTC'));
        $order = $this->findMagentoOrder($number);

        if (!$at || !$order) {
            return;
        }

        $date = $at->format('Y-m-d H:i:s');
        $id = (int) $order->getId();
        $connection = $order->getResource()->getConnection();
        $table = [$order->getResource(), 'getTable'];

        $connection->update($table('sales_order'), ['created_at' => $date, 'updated_at' => $date], ['entity_id = ?' => $id]);
        $connection->update($table('sales_order_grid'), ['created_at' => $date, 'updated_at' => $date], ['entity_id = ?' => $id]);
        $connection->update($table('sales_order_item'), ['created_at' => $date, 'updated_at' => $date], ['order_id = ?' => $id]);
        $connection->update($table('sales_order_status_history'), ['created_at' => $date], ['parent_id = ?' => $id]);

        foreach (['invoice', 'shipment'] as $document) {
            $connection->update($table('sales_' . $document), ['created_at' => $date, 'updated_at' => $date], ['order_id = ?' => $id]);
            $connection->update($table('sales_' . $document . '_grid'), ['created_at' => $date, 'order_created_at' => $date], ['order_id = ?' => $id]);
        }

        $db = KenedoPlatform::getDb();
        $db->setPreparedQuery(
            "UPDATE `#__cbx_order` SET `created_at` = :made, `paid_on` = IF(`paid` = '1', :paid, `paid_on`), `shipped_at` = IF(`shipped_at` IS NULL, NULL, :shipped) WHERE `id` = :id",
            ['made' => $date, 'paid' => $date, 'shipped' => $date, 'id' => $orderId]
        );
        $db->query();
    }

    protected function paymentMethod($quote)
    {
        $offered = array_keys($this->getPaymentMethods());

        return (string) ($offered[0] ?? '');
    }

    protected function shippingMethod($quote, $address)
    {
        foreach ($address->getAllShippingRates() as $rate) {
            if (!$rate->getErrorMessage()) {
                return (string) $rate->getCode();
            }
        }

        return '';
    }

    protected function comment($quoteId)
    {
        return 'Sample data: made from a ConfigBox quote.';
    }
}
