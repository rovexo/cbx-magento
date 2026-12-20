<?php

namespace Rovexo\Cbx\Plugin;

use Exception;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ProductFactory;
use Magento\Framework\DataObject;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Wishlist\Model\Wishlist as MagentoWishlist;
use Rovexo\Cbx\Model\BuyRequest\ConfigurationApplier;

/**
 * Class Wishlist
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class Wishlist
{
    protected $_storeManager;

    protected $_productFactory;

    protected $_applier;

    /**
     * Wishlist constructor.
     *
     * @param StoreManagerInterface $storeManager   Store Manager object
     * @param ProductFactory        $productFactory Product factory object
     * @param ConfigurationApplier  $applier        ConfigurationApplier object
     */
    public function __construct(
        StoreManagerInterface $storeManager,
        ProductFactory $productFactory,
        ConfigurationApplier $applier
    ) {
        $this->_storeManager = $storeManager;
        $this->_productFactory = $productFactory;
        $this->_applier = $applier;
    }

    /**
     * Put the ConfigBox configuration into the buy request before Magento reads it.
     *
     * Unlike the quote path this receives either a product or a bare id, so it reloads the
     * product for the wishlist's store first.
     *
     * @param MagentoWishlist              $subject        Core Wishlist object
     * @param Product|int                  $product        Product object or id
     * @param DataObject|array|string|null $request        Request object
     * @param bool                         $forciblySetQty Force qty or not
     *
     * @throws Exception
     *
     * @return array
     */
    public function beforeAddNewItem(
        MagentoWishlist $subject,
        $product,
        $request = null,
        $forciblySetQty = false
    ) {
        if ($product instanceof Product) {
            $productId = $product->getId();
            // Maybe force some store by wishlist internal properties
            $storeId = $product->hasWishlistStoreId() ?
                $product->getWishlistStoreId() : $product->getStoreId();
        } else {
            $productId = (int) $product;
            if ($request instanceof DataObject && $request->getStoreId()) {
                $storeId = $request->getStoreId();
            } else {
                $storeId = $this->_storeManager->getStore()->getId();
            }
        }

        $product = $this->_productFactory->create()
            ->setStoreId($storeId)
            ->load($productId);

        if ($request instanceof DataObject) {
            $this->_applier->apply($product, $request, null, false);
        }

        return [$product, $request, $forciblySetQty];
    }
}
