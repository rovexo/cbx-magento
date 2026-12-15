<?php

namespace Rovexo\Cbx\Plugin\CustomerData;

use Magento\Checkout\CustomerData\DefaultItem;

/**
 * The mini cart prints an option's value with Knockout's `text` binding (Magento_Checkout
 * minicart/item/default.html), unlike the cart page, checkout and mails, which treat the formatted
 * value as HTML. CbConfigurator::getFormattedOptionValue() escapes the configuration text for those,
 * so in the mini cart an answer like Tom's "Best" & Co read Tom&#039;s &quot;Best&quot; &amp; Co.
 *
 * For ConfigBox options only, the mini cart's copy is turned back into plain text; the text binding
 * escapes it itself, so this opens nothing.
 */
class MinicartOptionText
{
    /**
     * @param DefaultItem $subject
     * @param array       $result
     * @return array
     */
    public function afterGetItemData(DefaultItem $subject, $result)
    {
        if (!is_array($result) || empty($result['options']) || !is_array($result['options'])) {
            return $result;
        }

        foreach ($result['options'] as $i => $option) {
            if (is_array($option) && ($option['option_type'] ?? '') === 'configbox' && is_string($option['value'] ?? null)) {
                $result['options'][$i]['value'] = html_entity_decode($option['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $result;
    }
}
