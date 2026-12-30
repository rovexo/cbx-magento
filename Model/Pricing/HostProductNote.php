<?php
declare(strict_types=1);

namespace Rovexo\Cbx\Model\Pricing;

/**
 * Tells ConfigBox which Magento product a ConfigBox product is configured as, so that its prices carry the tax Magento
 * has for that product (the component's Pricing\Tax\HostProductRates asks Magento for the rate each time).
 *
 * Called where a product is shown or a cart line is priced: the product page (Observer\CbPrice) and the line's
 * configuration (BuyRequest\ConfigurationApplier). The component checks that the Magento product sells this ConfigBox
 * product before it takes note. A component without HostProductRates (before 4.2) is left alone.
 */
class HostProductNote
{
    /** @var string The component's class, by name: older components do not have it */
    const RATES = 'Rovexo\\CbxCore\\Pricing\\Tax\\HostProductRates';

    /**
     * @param int $cbProductId The ConfigBox product
     * @param int $mageProductId The Magento product it is sold as here
     * @return bool Whether the component took note
     */
    public function note(int $cbProductId, int $mageProductId): bool
    {
        if ($cbProductId <= 0 || $mageProductId <= 0 || !class_exists(self::RATES) || !class_exists('Rovexo\\CbxCore\\Cbx')) {
            return false;
        }

        return (bool) \Rovexo\CbxCore\Cbx::get(self::RATES)->noteShown($cbProductId, $mageProductId);
    }
}
