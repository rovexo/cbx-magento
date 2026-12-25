<?php

namespace Rovexo\Cbx\Plugin;

use Exception;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Rovexo\Cbx\Model\BuyRequest\ConfigurationApplier;

/**
 * Class Quote
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class Quote
{
    protected $_applier;

    /**
     * Quote constructor.
     *
     * @param ConfigurationApplier $applier ConfigurationApplier object
     */
    public function __construct(ConfigurationApplier $applier)
    {
        $this->_applier = $applier;
    }

    /**
     * Put the ConfigBox configuration into the buy request before Magento reads it.
     *
     * @param \Magento\Quote\Model\Quote $subject     Core Quote object
     * @param Product                    $product     Product object
     * @param null                       $request     Request object
     * @param string                     $processMode Process mode
     *
     * @throws Exception
     *
     * @return void
     */
    public function beforeAddProduct(
        \Magento\Quote\Model\Quote $subject,
        Product $product,
        $request = null,
        $processMode = AbstractType::PROCESS_MODE_FULL
    ) {
        if ($request instanceof \Magento\Framework\DataObject) {
            // The cart's own customer decides whether a ConfigBox product may go in (a cart of a REST or GraphQL
            // customer has no storefront session behind it)
            $this->_applier->apply($product, $request, (int) $subject->getCustomerId(), true, $subject);
        }
    }
}
