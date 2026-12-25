<?php
namespace Rovexo\Cbx\Model\ComponentObserver;

/**
 * A ConfigBox observer (KenedoObserver) the module registers itself (Observer\InitKenedo): leaves the kinds of the
 * dashboard's "Waiting for you" out that are Magento's work, not ConfigBox's (event onConfigboxDashboardQueueKinds,
 * cbx docs/customization/com_configbox_dashboard.md).
 *
 * Orders (kind `orders`): where Magento runs the checkout, every ConfigBox order is the mirror of a Magento order
 * (cbx_order.host_order_ref, Model\HostOrder\MirrorSync). Its status and payment follow Magento's order - "Confirm" and
 * "not paid yet" are done in Magento's Sales > Orders, by invoicing and shipping, not in ConfigBox's order list. A row
 * there would count the mirrors only (the orders of assistants and purchasing systems), lead to a list where nothing
 * can be confirmed, and stand beside Magento's own order queue. Quotes stay: they are ConfigBox's on Magento too.
 *
 * Tax exemptions leave by themselves (ConfigboxTaxReport::isOffered() is false on Magento).
 *
 * TO CHANGE IT: this observer runs after the customization folder's own observers, so a store does not undo it there.
 * Name a subclass of your own in your module's di.xml instead (Observer\InitKenedo's argument componentObservers, item
 * `dashboardQueue`) and return other keys from getKindsLeftOut() - an empty list keeps every kind.
 */
class DashboardQueue
{
    /**
     * @param \ConfigboxDashboardQueueKind[] $kinds key => kind
     * @return void
     */
    public function onConfigboxDashboardQueueKinds(&$kinds)
    {
        foreach ($this->getKindsLeftOut() as $key) {
            unset($kinds[$key]);
        }
    }

    /**
     * @return string[] The keys of the kinds that are Magento's work
     */
    protected function getKindsLeftOut()
    {
        if (!\ConfigboxCommerce2Settings::hostOwnsCheckout()) {
            return [];
        }

        return ['orders'];
    }
}
