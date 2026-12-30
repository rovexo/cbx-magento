<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * A credit memo about to be saved for the first time (sales_order_creditmemo_save_before, while it has no id yet) is marked
 * on the object - not stored, the table has no such column - so that Observer\CreditMemoCommission books only memos just
 * created, never an old one saved again for another reason.
 */
class CreditMemoCreated implements ObserverInterface
{
    const FLAG = 'cbx_just_created';

    public function execute(Observer $observer)
    {
        $creditMemo = $observer->getEvent()->getData('creditmemo');
        if ($creditMemo && !$creditMemo->getId()) {
            $creditMemo->setData(self::FLAG, true);
        }
    }
}
