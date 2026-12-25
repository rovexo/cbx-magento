<?php

namespace Rovexo\Cbx\Plugin\Catalog;

use Magento\Catalog\Helper\Product\Configuration;
use Magento\Catalog\Model\Product\Configuration\Item\ItemInterface;
use Magento\Quote\Model\Quote\Item\AbstractItem as QuoteItem;
use Rovexo\Cbx\Model\ConfigurationCode\LineCodes;

/**
 * Magento's cart page, mini cart and checkout list a line's options through this helper: a ConfigBox line gets the row
 * "Configuration code" under its configuration, while ConfigBox shows codes to customers (setting
 * show_configuration_code), as ConfigBox's own cart does.
 */
class CartItemConfigurationCode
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
     * @param Configuration $subject
     * @param array         $result
     * @param ItemInterface $item
     * @return array
     */
    public function afterGetCustomOptions(Configuration $subject, $result, ItemInterface $item)
    {
        if (!$item instanceof QuoteItem || !is_array($result) || !$this->lineCodes->configInfoOf($item) || !$this->lineCodes->shownToCustomers()) {
            return $result;
        }

        $code = $this->lineCodes->forCartItem($item);

        if ($code !== '') {
            $result[] = ['label' => $this->lineCodes->label(), 'value' => $code, LineCodes::ADDITIONAL_OPTION_MARK => true];
        }

        return $result;
    }
}
