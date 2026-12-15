<?php

namespace Rovexo\Cbx\Model\SampleData;

use Magento\Catalog\Api\Data\ProductCustomOptionInterfaceFactory;
use Magento\Catalog\Api\ProductCustomOptionRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Url as ProductUrl;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogUrlRewrite\Model\ProductUrlRewriteGenerator;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Rovexo\Cbx\Setup\Patch\Data\AddConfigboxProductIdAttribute;

/**
 * The Magento product a ConfigBox product of the unified sample data is sold as.
 *
 * On Magento a configurable product is a PAIR: the ConfigBox product (made by the library's seeder,
 * helpers/sampledata.php) and a Magento simple product carrying the `configbox` custom option and the
 * `configbox_product_id` attribute - the configurator renders on that product's page. This class makes
 * the Magento half; KenedoPlatformMagento2::sampleDataAfterProduct() calls it for every catalogue
 * product, new or found.
 *
 * Found again first by the mapping (a Magento product whose configbox_product_id is this product), then
 * by SKU; only when neither exists is one made. A Magento product that exists is left as it is - only
 * the mapping, the option flags and the URL rewrites are made sure of - the seeder's rule that whatever
 * a site holds already wins.
 *
 * THE BASE PRICE lives on the Magento product (as on every Magento product of this module: the option
 * adds ConfigBox's configuration total, which includes the ConfigBox product's own base price - one
 * base on both sides would count twice). For a ConfigBox product the seeder has just MADE, the base
 * price is moved: the Magento product gets it, the ConfigBox product gets 0. A ConfigBox product that
 * existed before is never changed, and its Magento twin is then made with price 0.
 */
class CatalogTwin
{
    /** ConfigBox's string type of a product title (configbox_strings.type). */
    private const STRING_PRODUCT_TITLE = 1;

    /** The category the demo's configurators are in, when the site has it (the demo theme's). */
    private const CONFIGURATOR_CATEGORY_URL_KEY = 'configurators';

    private $resource;
    private $productRepository;
    private $productFactory;
    private $productAction;
    private $optionRepository;
    private $optionFactory;
    private $storeManager;
    private $productUrl;
    private $urlGenerator;
    private $urlPersist;
    private $categories;
    private $indexers;

    public function __construct(
        ResourceConnection $resource,
        ProductRepositoryInterface $productRepository,
        ProductFactory $productFactory,
        ProductAction $productAction,
        ProductCustomOptionRepositoryInterface $optionRepository,
        ProductCustomOptionInterfaceFactory $optionFactory,
        StoreManagerInterface $storeManager,
        ProductUrl $productUrl,
        ProductUrlRewriteGenerator $urlGenerator,
        UrlPersistInterface $urlPersist,
        CategoryCollectionFactory $categories,
        IndexerRegistry $indexers
    ) {
        $this->resource = $resource;
        $this->productRepository = $productRepository;
        $this->productFactory = $productFactory;
        $this->productAction = $productAction;
        $this->optionRepository = $optionRepository;
        $this->optionFactory = $optionFactory;
        $this->storeManager = $storeManager;
        $this->productUrl = $productUrl;
        $this->urlGenerator = $urlGenerator;
        $this->urlPersist = $urlPersist;
        $this->categories = $categories;
        $this->indexers = $indexers;
    }

    /**
     * @param int    $cbProductId    The ConfigBox product
     * @param string $sku            Its SKU, also the Magento product's when one is made
     * @param string $title          Its English title, the Magento name when no translation is stored
     * @param bool   $cbProductIsNew Whether the seeder made the ConfigBox product in this run
     * @param bool   $inCatalogue    Whether it is in the demo's product list (then it goes into the
     *                               configurators category, when the site has one)
     * @return string What was done, one line for the seeder's output
     */
    public function ensure(int $cbProductId, string $sku, string $title, bool $cbProductIsNew, bool $inCatalogue): string
    {
        $db = $this->resource->getConnection();
        $titles = $this->titles($cbProductId);
        $name = $titles['en'] ?? $title;

        $magentoId = $this->findMapped($cbProductId);
        if (!$magentoId) {
            $magentoId = (int)$db->fetchOne(
                $db->select()->from($this->resource->getTableName('catalog_product_entity'), 'entity_id')->where('sku = ?', $sku)
            );
        }

        $made = false;
        if (!$magentoId) {
            $magentoId = $this->create($cbProductId, $sku, $name, $cbProductIsNew, $inCatalogue);
            $made = true;
        }

        $this->ensureOption($magentoId);
        $this->productAction->updateAttributes(
            [$magentoId],
            [AddConfigboxProductIdAttribute::ATTRIBUTE_CODE => $cbProductId],
            0
        );

        if ($made) {
            // Names per store view, from the ConfigBox product's own titles (de_DE <- de-DE).
            foreach ($this->storeManager->getStores(false) as $store) {
                $locale = (string)$store->getConfig('general/locale/code');
                $language = strtolower(substr($locale, 0, 2));
                if ($language !== 'en' && isset($titles[$language])) {
                    $this->productAction->updateAttributes([$magentoId], ['name' => $titles[$language]], (int)$store->getId());
                }
            }
        }

        $this->ensureUrlRewrites($magentoId);
        $this->reindexRows($magentoId);

        return sprintf('Magento product %s (id %d) %s', $sku, $magentoId, $made ? 'made and mapped' : 'mapped');
    }

    /** The Magento product already mapped to this ConfigBox product, 0 if none. */
    private function findMapped(int $cbProductId): int
    {
        $db = $this->resource->getConnection();
        $attributeId = (int)$db->fetchOne(
            $db->select()->from($this->resource->getTableName('eav_attribute'), 'attribute_id')
                ->where('attribute_code = ?', AddConfigboxProductIdAttribute::ATTRIBUTE_CODE)
                ->where('entity_type_id = ?', 4)
        );
        if (!$attributeId) {
            return 0;
        }
        foreach (['catalog_product_entity_int', 'catalog_product_entity_varchar'] as $table) {
            if (!$db->isTableExists($this->resource->getTableName($table))) {
                continue;
            }
            $id = (int)$db->fetchOne(
                $db->select()->from($this->resource->getTableName($table), 'entity_id')
                    ->where('attribute_id = ?', $attributeId)->where('store_id = 0')->where('value = ?', $cbProductId)->limit(1)
            );
            if ($id) {
                return $id;
            }
        }
        return 0;
    }

    /** @return array<string,string> language ('en', 'de', ...) => the ConfigBox product's title */
    private function titles(int $cbProductId): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchPairs(
            $db->select()->from($this->resource->getTableName('configbox_strings'), ['language_tag', 'text'])
                ->where('type = ?', self::STRING_PRODUCT_TITLE)->where('`key` = ?', $cbProductId)
        );
        $titles = [];
        foreach ($rows as $tag => $text) {
            if (trim((string)$text) !== '') {
                $titles[strtolower(substr((string)$tag, 0, 2))] = (string)$text;
            }
        }
        return $titles;
    }

    private function create(int $cbProductId, string $sku, string $name, bool $moveBasePrice, bool $inCatalogue): int
    {
        $db = $this->resource->getConnection();
        $cbProducts = $this->resource->getTableName('configbox_products');

        $price = 0.0;
        if ($moveBasePrice) {
            $price = (float)$db->fetchOne($db->select()->from($cbProducts, 'baseprice')->where('id = ?', $cbProductId));
            $db->update($cbProducts, ['baseprice' => 0], ['id = ?' => $cbProductId]);
        }

        $product = $this->productFactory->create();
        $product->setSku($sku);
        $product->setName($name);
        $product->setTypeId('simple');
        $product->setAttributeSetId((int)$product->getDefaultAttributeSetId());
        $product->setStatus(1);
        $product->setVisibility(4);
        $product->setTaxClassId($this->taxClassId());
        $product->setPrice($price);
        $product->setWebsiteIds(array_map(function ($website) {
            return (int)$website->getId();
        }, $this->storeManager->getWebsites()));
        $product->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);
        $product->setUrlKey($this->freeUrlKey($name, $sku));
        if ($inCatalogue) {
            $category = $this->categories->create()->addAttributeToFilter('url_key', self::CONFIGURATOR_CATEGORY_URL_KEY)
                ->setStoreId(0)->getFirstItem();
            if ($category->getId()) {
                $product->setCategoryIds([(int)$category->getId()]);
            }
        }
        return (int)$this->productRepository->save($product)->getId();
    }

    /** The product tax class "Taxable Goods" when the store has it, else the first product tax class. */
    private function taxClassId(): int
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('tax_class');
        $id = (int)$db->fetchOne($db->select()->from($table, 'class_id')->where('class_type = ?', 'PRODUCT')->where('class_name = ?', 'Taxable Goods'));
        return $id ?: (int)$db->fetchOne($db->select()->from($table, 'class_id')->where('class_type = ?', 'PRODUCT')->order('class_id')->limit(1));
    }

    /** The name as a URL key, or name + SKU when another product has it (the demo's own "workbench"). */
    private function freeUrlKey(string $name, string $sku): string
    {
        $db = $this->resource->getConnection();
        $key = $this->productUrl->formatUrlKey($name);
        $taken = (int)$db->fetchOne(
            $db->select()->from($this->resource->getTableName('url_rewrite'), 'url_rewrite_id')
                ->where('request_path = ?', $key . '.html')->limit(1)
        );
        return $taken ? $this->productUrl->formatUrlKey($name . ' ' . $sku) : $key;
    }

    /**
     * The `configbox` custom option (one per product) and the two flags the option repository does not
     * maintain - without them Magento leaves out the options block and the configurator never renders.
     */
    private function ensureOption(int $magentoId): void
    {
        $sku = (string)$this->resource->getConnection()->fetchOne(
            $this->resource->getConnection()->select()
                ->from($this->resource->getTableName('catalog_product_entity'), 'sku')->where('entity_id = ?', $magentoId)
        );
        $has = false;
        foreach ($this->optionRepository->getList($sku) as $option) {
            if ($option->getType() === 'configbox') {
                $has = true;
                break;
            }
        }
        if (!$has) {
            $option = $this->optionFactory->create();
            $option->setProductSku($sku);
            $option->setTitle('Configuration');
            $option->setType('configbox');
            $option->setIsRequire(1);
            $option->setSortOrder(1);
            $option->setPrice(0.0);
            $option->setPriceType('fixed');
            $this->optionRepository->save($option);
        }
        $this->resource->getConnection()->update(
            $this->resource->getTableName('catalog_product_entity'),
            ['has_options' => 1, 'required_options' => 1],
            ['entity_id = ?' => $magentoId]
        );
    }

    /**
     * The new product's own rows in the indexes the storefront reads. With the indexers on "Update by
     * Schedule" the save only queues them, and until cron runs (never, on a worktree slot) the product
     * page says "Out of stock" and leaves out the configurator. Rows only - never a full reindex.
     */
    private function reindexRows(int $magentoId): void
    {
        foreach (['cataloginventory_stock', 'inventory', 'catalog_product_price', 'catalog_category_product',
                     'catalogrule_product', 'catalogsearch_fulltext'] as $code) {
            try {
                $this->indexers->get($code)->reindexList([$magentoId]);
            } catch (\Throwable $e) {
                // An indexer this store does not have (MSI disabled...) - the others still matter.
            }
        }
    }

    /**
     * URL rewrites in every store view. A save makes them only when the url_key CHANGES, so a product
     * saved before a store view existed has none there (/de/workbench.html 404'd on 2026-12-12).
     */
    private function ensureUrlRewrites(int $magentoId): void
    {
        foreach ($this->storeManager->getStores(false) as $store) {
            $product = $this->productRepository->getById($magentoId, false, (int)$store->getId(), true);
            $product->setStoreId((int)$store->getId());
            $rewrites = $this->urlGenerator->generate($product);
            if ($rewrites) {
                $this->urlPersist->replace($rewrites);
            }
        }
    }
}
