<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * An order placed in Magento's back office (registered for the adminhtml area only, etc/adminhtml/events.xml) is marked
 * as the staff's: sales_order.cbx_placed_in_admin (etc/db_schema.xml). The customer did not make it, so an employee's
 * monthly order limit leaves it out (Model\ComponentObserver\HostOrderTotals).
 *
 * TO CHANGE IT: replace this observer in your module's etc/adminhtml/events.xml (same event, same observer name) or
 * name a subclass of it in your di.xml.
 */
class PlacedInAdmin implements ObserverInterface
{
    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getData('order');
        if ($order) {
            $order->setData('cbx_placed_in_admin', 1);
        }
    }
}
