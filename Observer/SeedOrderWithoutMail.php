<?php

namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Rovexo\Cbx\Model\HostOrder\SeedOrderPlacer;

/**
 * Orders of the sample data send their made-up customers no confirmation.
 */
class SeedOrderWithoutMail implements ObserverInterface
{
    public function execute(Observer $observer)
    {
        if (SeedOrderPlacer::$placing && $observer->getEvent()->getData('order')) {
            $observer->getEvent()->getData('order')->setCanSendNewEmailFlag(false);
        }
    }
}
