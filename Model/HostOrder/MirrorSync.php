<?php

namespace Rovexo\Cbx\Model\HostOrder;

use KenedoValidationException;
use KText;
use Magento\Directory\Model\RegionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\ComponentBoot;

/**
 * Keeps the ConfigBox mirror of a Magento order (cbx_order.host_order_ref) in step with it, and changes the
 * Magento order when a purchasing system cancels or corrects its purchase order.
 *
 * Magento to ConfigBox: status, payment and shipment, read from the order as it is now and handed to
 * ConfigboxHostOrderMirror::follow(). An order without a mirror - nearly all of a store's - costs one query and does
 * not start ConfigBox.
 */
class MirrorSync
{
    /** @var ResourceConnection */
    private $resource;
    /** @var OrderFactory */
    private $orderFactory;
    /** @var OrderRepositoryInterface */
    private $orderRepository;
    /** @var OrderManagementInterface */
    private $orderManagement;
    /** @var RegionFactory */
    private $regionFactory;
    /** @var ComponentBoot */
    private $boot;
    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        ResourceConnection $resource,
        OrderFactory $orderFactory,
        OrderRepositoryInterface $orderRepository,
        OrderManagementInterface $orderManagement,
        RegionFactory $regionFactory,
        ComponentBoot $boot,
        LoggerInterface $logger
    ) {
        $this->resource = $resource;
        $this->orderFactory = $orderFactory;
        $this->orderRepository = $orderRepository;
        $this->orderManagement = $orderManagement;
        $this->regionFactory = $regionFactory;
        $this->boot = $boot;
        $this->logger = $logger;
    }

    /**
     * Never fatal: a broken ConfigBox must not stop the store's order processing.
     *
     * @param string $incrementId
     * @return void
     */
    public function syncNumber($incrementId)
    {
        try {
            if ($this->hasMirror((string) $incrementId) && $this->boot->ensure('the ConfigBox mirror of order ' . $incrementId . ', not updated')) {
                // Loaded anew: the order a save event carries may be half of what is stored.
                $order = $this->load((string) $incrementId);
                if ($order) {
                    \ConfigboxHostOrderMirror::follow((string) $incrementId, $this->stateOf($order));
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: the mirror of order ' . $incrementId . ' could not be updated: ' . $e->getMessage());
        }
    }

    /**
     * @param string $incrementId
     * @return bool False as well where the table or the column is not there (Commerce not set up)
     */
    private function hasMirror($incrementId): bool
    {
        if ($incrementId === '') {
            return false;
        }

        try {
            $connection = $this->resource->getConnection();
            return (bool) $connection->fetchOne(
                $connection->select()->from($this->resource->getTableName('cbx_order'), 'id')->where('host_order_ref = ?', $incrementId)->limit(1)
            );
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param Order $order
     * @return array As ConfigboxHostOrderMirror::follow() takes it
     */
    private function stateOf(Order $order): array
    {
        $shipments = $order->getShipmentsCollection();
        $shipped = $shipments && $shipments->getSize() > 0 && !$order->canShip();
        $state = (string) $order->getState();

        if ($state === Order::STATE_CANCELED) {
            $status = 'cancelled';
        } elseif ($state === Order::STATE_COMPLETE) {
            $status = 'completed';
        } elseif ($shipped) {
            $status = 'shipped';
        } elseif ($state === Order::STATE_PROCESSING) {
            $status = 'confirmed';
        } else {
            // New, on hold, in payment review; closed (refunded) leaves the mirror where it was.
            $status = 'pending';
        }

        $out = [
            'status' => $status,
            'paid' => (float) $order->getBaseTotalInvoiced() > 0 && (float) $order->getBaseTotalDue() < 0.005 && $state !== Order::STATE_CLOSED,
            'carrier' => '',
            'trackingNumber' => '',
            'shippedAt' => null,
        ];

        if ($shipments && $shipments->getSize() > 0) {
            $numbers = [];
            foreach ($shipments as $shipment) {
                $out['shippedAt'] = max((string) $out['shippedAt'], (string) $shipment->getCreatedAt());
                foreach ($shipment->getAllTracks() as $track) {
                    $numbers[] = trim((string) $track->getTrackNumber());
                    $out['carrier'] = trim((string) $track->getTitle()) ?: $out['carrier'];
                }
            }
            $out['trackingNumber'] = mb_substr(implode(', ', array_unique(array_filter($numbers, 'strlen'))), 0, 190);
            $out['carrier'] = mb_substr($out['carrier'], 0, 190);
        }

        return $out;
    }

    /**
     * @param string $incrementId
     * @return void
     * @throws KenedoValidationException when Magento does not let it be cancelled
     */
    public function cancel($incrementId)
    {
        $order = $this->require($incrementId);

        if ($order->isCanceled()) {
            return;
        }

        // Magento cancels what is left of a partly shipped order; a purchasing system cancels all or nothing.
        if ($order->hasShipments() || $order->hasInvoices() || !$order->canCancel() || !$this->orderManagement->cancel((int) $order->getId())) {
            throw new KenedoValidationException(KText::_('COMMERCE2_HOST_ORDER_NOT_CANCELLABLE', 'It is being processed and can no longer be cancelled. Please contact the store.'));
        }
    }

    /**
     * @param string $incrementId
     * @param object $update customer_reference, billing_address_snapshot, shipping_address_snapshot
     * @return void
     * @throws KenedoValidationException
     */
    public function update($incrementId, $update)
    {
        $order = $this->require($incrementId);

        if ($order->isCanceled() || $order->hasShipments() || $order->hasInvoices()) {
            throw new KenedoValidationException(KText::_('COMMERCE2_HOST_ORDER_NOT_CHANGEABLE', 'It is being processed and can no longer be changed. Please contact the store.'));
        }

        foreach (['billing' => $order->getBillingAddress(), 'shipping' => $order->getShippingAddress()] as $kind => $address) {
            $snapshot = json_decode((string) ($update->{$kind . '_address_snapshot'} ?? ''), true);
            if ($address && is_array($snapshot) && !empty($snapshot['line1'])) {
                // Tax and shipping stay as ordered, so the address has to stay in their reach.
                if (strtoupper((string) ($snapshot['country_code'] ?? '')) !== strtoupper((string) $address->getCountryId())) {
                    throw new KenedoValidationException(KText::_('COMMERCE2_HOST_ORDER_OTHER_COUNTRY', 'An address in another country changes tax and shipping. Please cancel the order and send a new one.'));
                }
                $this->applySnapshot($address, $snapshot, (string) $address->getFirstname(), (string) $address->getLastname());
            }
        }

        if (trim((string) ($update->customer_reference ?? '')) !== '' && $order->getPayment()->getPoNumber()) {
            $order->getPayment()->setPoNumber((string) $update->customer_reference);
        }

        $order->addCommentToStatusHistory('The purchasing system changed its purchase order: addresses and order number as it sent them.');
        $this->orderRepository->save($order);
    }

    /**
     * @param string $incrementId
     * @return array|null number, shippingNet, shippingTax of the newest invoice
     */
    public function getInvoice($incrementId)
    {
        $order = $this->load((string) $incrementId);

        if (!$order || !$order->hasInvoices()) {
            return null;
        }

        $invoice = $order->getInvoiceCollection()->setOrder('entity_id', 'DESC')->getFirstItem();

        return [
            'number' => (string) $invoice->getIncrementId(),
            'shippingNet' => (float) $order->getBaseShippingInvoiced(),
            'shippingTax' => (float) $order->getBaseShippingInvoiced() > 0 ? (float) $order->getBaseShippingTaxAmount() : 0.0,
        ];
    }

    /**
     * @param string $incrementId
     * @return array|null What the order charges, base currency: shippingNet, grandTotal, shippingTitle
     */
    public function getCharges($incrementId)
    {
        return $this->getChargesByNumber([(string) $incrementId])[(string) $incrementId] ?? null;
    }

    /**
     * The same for many orders in one query (the order lists).
     *
     * @param string[] $incrementIds
     * @return array[] Number => shippingNet, grandTotal, shippingTitle; numbers Magento does not have are left out
     */
    public function getChargesByNumber(array $incrementIds)
    {
        $numbers = array_values(array_unique(array_filter(array_map('strval', $incrementIds), 'strlen')));
        if (!$numbers) {
            return [];
        }

        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->from(
                $this->resource->getTableName('sales_order', 'sales'),
                ['increment_id', 'base_shipping_amount', 'base_shipping_discount_amount', 'base_grand_total', 'shipping_description']
            )
            ->where('increment_id IN (?)', $numbers);

        $charges = [];
        foreach ($connection->fetchAll($select) as $row) {
            $charges[(string) $row['increment_id']] = [
                'shippingNet' => (float) $row['base_shipping_amount'] - (float) $row['base_shipping_discount_amount'],
                'grandTotal' => (float) $row['base_grand_total'],
                'shippingTitle' => (string) $row['shipping_description'],
            ];
        }

        return $charges;
    }

    /**
     * A ConfigBox address snapshot on a Magento quote or order address.
     *
     * @param \Magento\Framework\DataObject $target
     * @param array $snapshot
     * @param string $firstname Where the snapshot names nobody
     * @param string $lastname
     * @return void
     */
    public function applySnapshot($target, array $snapshot, $firstname, $lastname)
    {
        $name = trim((string) ($snapshot['recipient_name'] ?? ''));
        $parts = $name !== '' ? preg_split('/\s+/', $name, 2) : [];

        $target->setFirstname($parts[0] ?? $firstname);
        $target->setLastname($parts[1] ?? ($parts[0] ?? $lastname));
        $target->setCompany((string) ($snapshot['organization'] ?? ''));
        $target->setStreet(array_values(array_filter([(string) $snapshot['line1'], (string) ($snapshot['line2'] ?? '')], 'strlen')));
        $target->setCity((string) ($snapshot['city'] ?? ''));
        $target->setPostcode((string) ($snapshot['postal_code'] ?? ''));
        $target->setCountryId(strtoupper((string) ($snapshot['country_code'] ?? '')));
        $target->setRegionId(null);
        $target->setRegion(null);

        if (!empty($snapshot['subdivision_code'])) {
            // ISO 3166-2 code: Magento keeps some countries' regions with the prefix (CZ-64), others without (US: AL)
            $code = strtoupper((string) $snapshot['subdivision_code']);
            $region = $this->regionFactory->create()->loadByCode($code, $target->getCountryId());
            $short = preg_replace('/^[A-Z]{2}-/', '', $code);
            if (!$region->getId() && $short !== $code) {
                $region = $this->regionFactory->create()->loadByCode($short, $target->getCountryId());
            }
            if ($region->getId()) {
                $target->setRegionId((int) $region->getId());
                $target->setRegion((string) $region->getName());
            }
        }

        // The number alone: Magento refuses an address whose phone number has letters in it ("ext. 12")
        $phone = \ConfigboxPhoneHelper::getPlainNumber($snapshot['phone'] ?? '');
        if ($phone !== '') {
            $target->setTelephone($phone);
        }
    }

    /**
     * @param string $incrementId
     * @return Order|null
     */
    private function load($incrementId)
    {
        $order = $this->orderFactory->create()->loadByIncrementId($incrementId);

        return $order->getId() ? $order : null;
    }

    /**
     * @param string $incrementId
     * @return Order
     * @throws KenedoValidationException
     */
    private function require($incrementId)
    {
        $order = $this->load((string) $incrementId);

        if (!$order) {
            throw new KenedoValidationException(KText::_('COMMERCE2_HOST_ORDER_GONE', 'The shop has no such order any more. Please contact the store.'));
        }

        return $order;
    }
}
