<?php

namespace Rovexo\Cbx\Plugin\Sales;

use Magento\Sales\Block\Adminhtml\Items\Column\DefaultColumn;
use Magento\Sales\Model\Order\Item as OrderItem;
use Rovexo\Cbx\Model\ConfigurationCode\LineCodes;

/**
 * Staff see every ConfigBox line's configuration code on Magento's admin order, invoice and credit memo, also when
 * customers do not (setting show_configuration_code off when the order was placed). A line without a code says why
 * there is none. There is no "Generate the code again" here (Martin, 2026-12-25).
 *
 * The texts are ConfigBox's (KText keys COMMERCE2_PDF_CONFIGURATION_CODE and CONFIGURATION_CODE_MISSING), so a store
 * changes them in its overrides.ini.
 */
class AdminOrderItemConfigurationCode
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

    /**
     * @param DefaultColumn $subject
     * @param array         $result
     * @return array
     */
    public function afterGetOrderOptions(DefaultColumn $subject, $result)
    {
        $item = $subject->getItem();
        $orderItem = ($item instanceof OrderItem) ? $item : ($item && $item->getOrderItem() ? $item->getOrderItem() : null);
        $frozen = $orderItem ? $this->lineCodes->frozenOn($orderItem) : null;

        if (!is_array($result) || !$frozen || !empty($frozen['shown_to_customer'])) {
            // Placed before this, no ConfigBox line, or already among the options the customer sees too
            return $result;
        }

        if ((string) $frozen['code'] !== '') {
            $result[] = ['label' => $this->lineCodes->label(), 'value' => (string) $frozen['code']];
        } elseif ((string) $frozen['problem'] !== '') {
            $when = (string) $frozen['problem_at'] !== '' ? ' (' . $frozen['problem_at'] . ')' : '';
            $result[] = ['label' => \KText::_('CONFIGURATION_CODE_MISSING', 'No configuration code'), 'value' => $frozen['problem'] . $when];
        }

        return $result;
    }
}
