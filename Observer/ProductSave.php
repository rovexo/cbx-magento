<?php

namespace Rovexo\Cbx\Observer;

use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\Store;
use Rovexo\Cbx\Plugin\Ui\DataProvider\Product\Form\Modifier\CustomOptionsPlugin;
use Rovexo\Cbx\Setup\Patch\Data\AddConfigboxProductIdAttribute;

/**
 * Keeps the `configbox_product_id` product attribute in step with the ConfigBox custom option.
 *
 * The admin picks the ConfigBox product in the Customizable Options grid (the field
 * CustomOptionsPlugin injects), which is not an attribute input — so the posted value arrives on
 * the option data and is written to the attribute here.
 *
 * Writes with ProductAction::updateAttributes rather than a repository save: this runs inside
 * catalog_product_save_after, and re-saving the product from its own save observer would recurse.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ProductSave implements ObserverInterface
{
    /**
     * @var ProductAction
     */
    protected $_productAction;

    /**
     * ProductSave constructor.
     *
     * @param ProductAction $productAction Product attribute writer
     */
    public function __construct(ProductAction $productAction)
    {
        $this->_productAction = $productAction;
    }

    /**
     * Map or unmap the saved product.
     *
     * @param Observer $observer catalog_product_save_after observer
     *
     * @return $this
     */
    public function execute(Observer $observer)
    {
        $product = $observer->getProduct();
        $productOptions = $product->getOptions();

        // A save that carries no options at all says nothing about the mapping — a partial
        // update through the API must not clear it.
        if (!$productOptions) {
            return $this;
        }

        $cbProductId = null;
        $hasCbOption = false;

        foreach ($productOptions as $option) {
            if ($option['type'] !== CustomOptionsPlugin::TYPE_CONFIG_BOX) {
                continue;
            }

            $hasCbOption = true;

            // Absent when the save did not come from the admin form (an API caller sets the
            // attribute directly instead) — leave the existing mapping alone in that case.
            if ($option[CustomOptionsPlugin::FIELD_CONFIG_BOX_SELECT]) {
                $cbProductId = (int) $option[CustomOptionsPlugin::FIELD_CONFIG_BOX_SELECT];
            }
        }

        // The ConfigBox option was removed from the product: the mapping goes with it.
        if (!$hasCbOption) {
            $cbProductId = null;
        } elseif ($cbProductId === null) {
            return $this;
        }

        $this->_productAction->updateAttributes(
            [(int) $product->getId()],
            [AddConfigboxProductIdAttribute::ATTRIBUTE_CODE => $cbProductId],
            Store::DEFAULT_STORE_ID
        );

        return $this;
    }
}
