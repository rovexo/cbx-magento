<?php

namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\HostOrder\MirrorSync;

/**
 * A Magento order, one of its shipments or a tracking number was saved: its ConfigBox mirror follows (MirrorSync).
 * Global, as staff ship and invoice in the admin, and extensions over REST or cron.
 */
class HostOrderChanged implements ObserverInterface
{
    /** @var MirrorSync */
    private $mirrorSync;

    public function __construct(MirrorSync $mirrorSync)
    {
        $this->mirrorSync = $mirrorSync;
    }

    public function execute(Observer $observer)
    {
        $event = $observer->getEvent();
        $order = $event->getData('order');

        foreach (['shipment', 'track'] as $key) {
            if (!$order && $event->getData($key)) {
                $holder = $key === 'track' ? $event->getData($key)->getShipment() : $event->getData($key);
                $order = $holder ? $holder->getOrder() : null;
            }
        }

        if ($order && $order->getIncrementId()) {
            $this->mirrorSync->syncNumber((string) $order->getIncrementId());
        }
    }
}
