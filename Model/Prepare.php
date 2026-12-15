<?php

namespace Rovexo\Cbx\Model;

use Exception;
use KenedoModel;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Calculation;
use Rovexo\Cbx\Setup\Patch\Data\AddConfigboxProductIdAttribute;

/**
 * Class Prepare
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class Prepare
{
    protected $_registry;
    protected $_taxCalculation;
    protected $_storeManager;
    protected $_productRepository;

    /**
     * Memoized per request — the configurator, the price observer and the option block all ask
     * for the same product's mapping while rendering one page.
     *
     * @var array<int,int|null>
     */
    private $cbProductIds = [];

    /**
     * Prepare constructor.
     *
     * @param Registry                  $registry          Registry object
     * @param Calculation               $taxCalculation    Calculation object
     * @param StoreManagerInterface     $storeManager      StoreManager object
     * @param ProductRepositoryInterface $productRepository Product repository
     */
    public function __construct(
        Registry $registry,
        Calculation $taxCalculation,
        StoreManagerInterface $storeManager,
        ProductRepositoryInterface $productRepository
    ) {
        $this->_registry = $registry;
        $this->_taxCalculation = $taxCalculation;
        $this->_storeManager = $storeManager;
        $this->_productRepository = $productRepository;
    }

    /**
     * The ConfigBox product a Magento product is mapped to, or null.
     *
     * Reads the `configbox_product_id` product attribute. It used to be a row in the private
     * `configbox_magento_xref_mprod_cbprod` table, which nothing outside the admin could write
     * and nothing cleaned up on delete — see finding 7 in
     * docs/architecture/product-integration-review.md.
     *
     * @param int $magentoProductId Magento product ID
     *
     * @return int|null
     */
    public function getCbProductId($magentoProductId)
    {
        $magentoProductId = (int) $magentoProductId;

        if (!$magentoProductId) {
            return null;
        }

        if (!array_key_exists($magentoProductId, $this->cbProductIds)) {
            try {
                $product = $this->_productRepository->getById($magentoProductId);
                $value = $product->getData(AddConfigboxProductIdAttribute::ATTRIBUTE_CODE);
            } catch (NoSuchEntityException $e) {
                $value = null;
            }

            $this->cbProductIds[$magentoProductId] = $value ? (int) $value : null;
        }

        return $this->cbProductIds[$magentoProductId];
    }

    /**
     * @param object $product Magento product object
     * @return float Tax rate
     * @throws NoSuchEntityException
     */
    public function getTaxRate($product)
    {
        // Figure out the tax percentage of the product..
        $store = $this->_storeManager->getStore();
        $request = $this->_taxCalculation->getRateRequest(null, null, null, $store);
        $taxClassId = $product->getTaxClassId();
        $percent = $this->_taxCalculation->getRate(
            $request->setProductClassId($taxClassId)
        );
        return $percent;
    }

    /**
     * List is sorted by title
     *
     * @throws Exception
     * @return object[]
     */
    public function getCbProducts()
    {
        $model = KenedoModel::getModel('ConfigboxModelAdminProducts');
        return $model->getRecords(
            [],
            [],
            [['propertyName' => 'title', 'direction', 'ASC']]
        );
    }
}
