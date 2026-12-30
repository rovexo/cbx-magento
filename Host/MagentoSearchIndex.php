<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Magento\Framework\App\ObjectManager;
use Rovexo\Cbx\Model\Search\SiteSearchAdapter;
use Rovexo\CbxCore\Framework\Platform\SearchIndex;

/**
 * Magento's Catalog Search: Model\Search\SiteSearchAdapter writes each product's document into the hidden searchable attribute
 * cbx_search_text of the Magento products that sell it, one value per store view in that store's language. Writing it is what marks
 * those products for Magento's indexer ("Update by Schedule": the attribute table's changelog; "Update on Save": at once).
 */
class MagentoSearchIndex implements SearchIndex
{
    /**
     * @return bool false before the module's attribute exists (setup:upgrade not run yet)
     */
    public function updateSearchIndex(array $productIds): bool
    {
        return (bool) ObjectManager::getInstance()->get(SiteSearchAdapter::class)->update($productIds);
    }
}
