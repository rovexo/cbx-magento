<?php

namespace Rovexo\Cbx\Model\Search;

use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Indexer\CacheContext;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Setup\Patch\Data\AddCbxSearchTextAttribute;

/**
 * ConfigBox's site search on Magento: puts each ConfigBox product's search document
 * (\ConfigboxSearchIndexHelper::getDocument(), the same one Joomla's Smart Search and WordPress's search get) into
 * Magento's Catalog Search, on the Magento products that sell it.
 *
 * The document goes into the hidden searchable attribute cbx_search_text, one value per store view, in the
 * ConfigBox language of that store's locale. Writing it through the product action is what tells Magento's indexer:
 * with "Update by Schedule" the attribute table's changelog lists the products and the next indexer run (cron's
 * indexer_update_all_views) re-reads only them; with "Update on Save" Catalog Search re-reads them at once. Nothing
 * here rebuilds the whole index.
 *
 * The pages that list those products (search results, categories, the product's own) are then taken out of Magento's
 * page cache by their product tags (clean_cache_by_tags), as a product save does: otherwise a search page cached
 * before a product went off sale would still list it until the cache expires.
 *
 * Called by KenedoPlatformMagento2::updateSearchIndex() at the end of every request that changed ConfigBox's
 * catalog (ObserverSearchIndex, ConfigboxSearchIndexHelper::flushPendingUpdates()), and by
 * bin/magento configbox:search-index for all products at once.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class SiteSearchAdapter
{
    /** The separator between the document's values: a line per value, so no two words run together */
    protected const SEPARATOR = "\n";

    protected $collectionFactory;

    protected $productAction;

    protected $storeManager;

    protected $scopeConfig;

    protected $eavConfig;

    protected $logger;

    protected $cacheContext;

    protected $eventManager;

    public function __construct(
        CollectionFactory $collectionFactory,
        ProductAction $productAction,
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        EavConfig $eavConfig,
        LoggerInterface $logger,
        ?CacheContext $cacheContext = null,
        ?EventManager $eventManager = null
    ) {
        $this->cacheContext = $cacheContext ?? ObjectManager::getInstance()->get(CacheContext::class);
        $this->eventManager = $eventManager ?? ObjectManager::getInstance()->get(EventManager::class);
        $this->collectionFactory = $collectionFactory;
        $this->productAction = $productAction;
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->eavConfig = $eavConfig;
        $this->logger = $logger;
    }

    /**
     * Re-reads these ConfigBox products into the Magento products that sell them. A product that is no longer
     * indexable (unpublished, deleted) gets an empty text, so it is found by its Magento data only.
     *
     * @param int[] $cbProductIds
     * @return bool|null NULL before setup:upgrade made the attribute
     */
    public function update(array $cbProductIds): ?bool
    {
        if (!$this->attributeExists()) {
            return null;
        }

        $cbProductIds = array_values(array_unique(array_filter(array_map('intval', $cbProductIds))));
        if (!$cbProductIds) {
            return true;
        }

        $magentoIds = $this->getMagentoProductIds($cbProductIds);
        if (!$magentoIds) {
            return true;
        }

        foreach ($this->storeManager->getStores() as $store) {

            $storeId = (int) $store->getId();
            $languageTag = $this->getLanguageTag($storeId);

            // One write per distinct text, so a store view's products that share a ConfigBox product go together
            $byText = [];
            foreach ($magentoIds as $magentoId => $cbProductId) {
                $byText[$this->getText($cbProductId, $languageTag)][] = $magentoId;
            }

            foreach ($byText as $text => $ids) {
                $this->productAction->updateAttributes(
                    $ids,
                    [AddCbxSearchTextAttribute::ATTRIBUTE_CODE => (string) $text],
                    $storeId
                );
            }
        }

        $this->cleanPages(array_keys($magentoIds));

        return true;
    }

    /**
     * Takes the pages that show these Magento products out of the page cache (built-in and Varnish alike).
     *
     * @param int[] $magentoIds
     */
    protected function cleanPages(array $magentoIds): void
    {
        try {
            $this->cacheContext->registerEntities(Product::CACHE_TAG, $magentoIds);
            $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $this->cacheContext]);
        } catch (\Throwable $e) {
            $this->logger->warning('ConfigBox could not clean the page cache of products ' . implode(', ', $magentoIds) . ': ' . $e->getMessage());
        }
    }

    /**
     * Every Magento product that sells a ConfigBox product, all of them re-read: after installing, after a change of
     * a store's own search fields (code, not data), after writing the catalog with raw SQL.
     *
     * @return int How many ConfigBox products were handed over
     */
    public function updateAll(): int
    {
        $cbProductIds = array_values(array_unique($this->getMagentoProductIds()));
        $this->update($cbProductIds);
        return count($cbProductIds);
    }

    /**
     * The document as one text: every field's values, a line each.
     *
     * @param int $cbProductId
     * @param string $languageTag
     * @return string '' for a product that is not indexable
     */
    public function getText(int $cbProductId, string $languageTag): string
    {
        $document = \ConfigboxSearchIndexHelper::getDocument($cbProductId, $languageTag);
        if (!$document) {
            return '';
        }

        $lines = [];
        foreach ($document['fields'] as $field) {
            foreach ((array) $field['values'] as $value) {
                $value = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)));
                if ($value !== '') {
                    $lines[$value] = $value;
                }
            }
        }

        return implode(self::SEPARATOR, $lines);
    }

    /**
     * The ConfigBox language a store view's texts are in: its locale's (de_DE: de-DE), else one of the same
     * language (en_US: en-GB where ConfigBox has no en-US), else ConfigBox's first language.
     *
     * @param int $storeId
     * @return string
     */
    public function getLanguageTag(int $storeId): string
    {
        $locale = (string) $this->scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId);
        $wanted = str_replace('_', '-', $locale);
        $tags = array_values(\ConfigboxSearchIndexHelper::getLanguageTags());

        if (in_array($wanted, $tags, true)) {
            return $wanted;
        }

        $language = strtolower(substr($wanted, 0, 2));
        foreach ($tags as $tag) {
            if (strtolower(substr($tag, 0, 2)) === $language) {
                return $tag;
            }
        }

        return $tags[0] ?? $wanted;
    }

    /**
     * @param int[]|null $cbProductIds NULL for all
     * @return int[] Magento product id => ConfigBox product id
     */
    protected function getMagentoProductIds(?array $cbProductIds = null): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addAttributeToSelect('configbox_product_id');
        if ($cbProductIds === null) {
            $collection->addAttributeToFilter('configbox_product_id', ['gt' => 0]);
        } else {
            $collection->addAttributeToFilter('configbox_product_id', ['in' => $cbProductIds]);
        }

        $ids = [];
        foreach ($collection as $product) {
            $ids[(int) $product->getId()] = (int) $product->getData('configbox_product_id');
        }

        return $ids;
    }

    protected function attributeExists(): bool
    {
        try {
            return (bool) $this->eavConfig->getAttribute('catalog_product', AddCbxSearchTextAttribute::ATTRIBUTE_CODE)
                ->getId();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
