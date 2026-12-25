<?php

namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Rovexo\Cbx\Model\ConfigurationCode\LineCodes;

/**
 * The configuration code on Magento's order items (Model\ConfigurationCode\LineCodes).
 *
 * - sales_model_service_quote_submit_before: before the order's transaction, the codes are made and frozen on its items.
 *   Another system that gives out codes is asked here, while no lock is held.
 * - sales_model_service_quote_submit_success: a code made for a document is used up.
 */
class ConfigurationCodeOnOrder implements ObserverInterface
{
    /** @var LineCodes */
    protected $lineCodes;

    /**
     * @param LineCodes $lineCodes
     */
    public function __construct(LineCodes $lineCodes)
    {
        $this->lineCodes = $lineCodes;
    }

    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getData('order');

        if (!$order instanceof Order) {
            return;
        }

        if ($observer->getEvent()->getName() === 'sales_model_service_quote_submit_success') {
            $this->lineCodes->markUsed($order);
        } else {
            $this->lineCodes->freezeOnOrder($order);
        }
    }
}
