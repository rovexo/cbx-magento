<?php

namespace Rovexo\Cbx\Model\Product\Option\Validator;

use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Option\Validator\DefaultValidator;

/**
 * Validator for custom options of type `configbox`.
 *
 * Magento validates every option through Validator\Pool, which is a di.xml map keyed by option
 * type with a `default` fallback. The default validator insists that an option carry a
 * price_type from the allowed range AND a numeric price:
 *
 *     return $this->isInRange($option->getPriceType(), $this->priceTypes)
 *         && $this->isNumber($option->getPrice());
 *
 * A configurator has no price of its own — the price is whatever the customer configures, read
 * back out of the stored configuration at add-to-cart time — so a `configbox` option row has
 * neither, and no `catalog_product_option_price` row exists for it. The admin form happens to
 * satisfy the default validator because it POSTs both fields; an option LOADED from the
 * database does not, which made every ProductRepository::save() of a product carrying a
 * ConfigBox option throw `Invalid option value`. That closed the product API, the CLI and any
 * script to ConfigBox products entirely.
 *
 * This accepts exactly one extra case — both fields absent — and delegates everything else to
 * the default validator, so a malformed option is still rejected and the admin round-trip is
 * validated exactly as before.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class Configbox extends DefaultValidator
{
    /**
     * Validate the option's price fields.
     *
     * @param Option $option Option being validated
     *
     * @return bool
     */
    protected function validateOptionValue(Option $option)
    {
        if ($this->carriesNoPriceOfItsOwn($option)) {
            return true;
        }

        return parent::validateOptionValue($option);
    }

    /**
     * Whether the option has neither a price nor a price type — the shape a configurator option
     * has when it is loaded from the database.
     *
     * Deliberately narrow: a HALF-filled option (a price without a type, or a type without a
     * price) is still handed to the default validator and still rejected.
     *
     * @param Option $option Option being validated
     *
     * @return bool
     */
    private function carriesNoPriceOfItsOwn(Option $option)
    {
        $priceType = $option->getPriceType();
        $price = $option->getPrice();

        return ($priceType === null || $priceType === '') && ($price === null || $price === '');
    }
}
