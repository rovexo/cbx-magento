<?php

namespace Rovexo\Cbx\Model\Customer\Attribute\Source;

use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;

/**
 * The options of the customer attribute "ConfigBox permissions" (cbx_permissions): what a storefront
 * customer may do for the store. Magento has no user groups beside the customer group (which carries
 * prices), so this attribute is where a customer gets a ConfigBox capability -
 * KenedoPlatformMagento2::canPlatformUser() reads it. The values are ConfigBox's capability names.
 */
class Permissions extends AbstractSource
{
    /** Capability name => label */
    public const CAPABILITIES = [
        'approvals' => 'Decide approvals',
        'price_quotes' => 'Price quotes',
    ];

    public function getAllOptions()
    {
        if ($this->_options === null) {
            $this->_options = [];
            foreach (self::CAPABILITIES as $value => $label) {
                $this->_options[] = ['value' => $value, 'label' => __($label)];
            }
        }
        return $this->_options;
    }
}
