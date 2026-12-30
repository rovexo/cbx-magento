<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use ConfigboxUserHelper;
use KLog;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Framework\Platform\HostCommerce;
use Rovexo\CbxCore\Framework\Platform\Urls;
use Throwable;

/**
 * Magento's cart, checkout and product pages sell ConfigBox's products: what CBX asks of them.
 */
class MagentoHostCommerce implements HostCommerce
{
    /** @var array<string, float> getHostProductPriceNet() of this request */
    protected array $prices = [];

    /** @var array<string, string> getHostProductUrl() of this request, by store view and ConfigBox product */
    protected array $productUrls = [];

    public function hostOwnsCart(): bool
    {
        return true;
    }

    public function hostOwnsCheckout(): bool
    {
        return true;
    }

    public function hostOwnsProductPages(): bool
    {
        return true;
    }

    /**
     * in_cart=1: Magento\Checkout\Controller\Cart::getBackUrl() then sends the visitor to the cart after the add (keeping the
     * "You added … to your shopping cart" message). The store's default (checkout/cart/redirect_to_cart = 0) returns to the
     * product page, so the advisor's "you are being taken to the cart" ended there.
     */
    public function getHostCartSubmitFields(): array
    {
        return ['in_cart' => '1'];
    }

    /**
     * The shop's start page in the current store view: where "Continue shopping" and "Configure a product" lead, as Magento
     * has no ConfigBox product list. '' when the URL builder is not there.
     */
    public function getHostShopUrl(): string
    {
        try {
            return (string) ObjectManager::getInstance()->get(UrlInterface::class)->getUrl('');
        } catch (Throwable $e) {
            KLog::log('Could not build the Magento shop URL: ' . $e->getMessage(), 'warning');

            return '';
        }
    }

    /**
     * The product's page in the shop (product feed, assistants' tools); '' when no enabled, visible Magento product sells it.
     */
    public function getHostProductUrl(int $cbProductId): string
    {
        $key = $this->getStoreId() . ':' . $cbProductId;

        if (!isset($this->productUrls[$key])) {
            $urls = Cbx::get(Urls::class);
            $this->productUrls[$key] = $urls instanceof MagentoUrls ? $urls->getMappedProductUrl($cbProductId) : (new MagentoUrls())->getMappedProductUrl($cbProductId);
        }

        return $this->productUrls[$key];
    }

    /**
     * One page per active store view, for the product form's "View in the shop": the Magento product mapped to it
     * (configbox_product_id), loaded in that view's scope, so a product disabled or hidden there is left out, and the URL has
     * that view's URL key and store code. Empty when no enabled, visible Magento product is mapped: the form then says the
     * product has no page in the shop, instead of linking to ConfigBox's route, which from the back office is an admin URL.
     */
    public function getStorefrontProductUrls(int $productId): ?array
    {
        $urls = [];

        try {
            $objectManager = ObjectManager::getInstance();
            $criteria = $objectManager->create(SearchCriteriaBuilder::class);
            $criteria->addFilter('configbox_product_id', $productId, 'eq');

            $repository = $objectManager->get(ProductRepositoryInterface::class);
            $mappedIds = [];
            foreach ($repository->getList($criteria->create())->getItems() as $product) {
                $mappedIds[] = (int) $product->getId();
            }

            $scopeConfig = $objectManager->get(ScopeConfigInterface::class);
            $storeManager = $objectManager->get(StoreManagerInterface::class);
            $defaultView = $storeManager->getDefaultStoreView();

            foreach ($storeManager->getStores(false) as $store) {
                if (!$store->isActive()) {
                    continue;
                }
                foreach ($mappedIds as $mappedId) {
                    $product = $repository->getById($mappedId, false, (int) $store->getId(), true);
                    if ((int) $product->getStatus() !== Status::STATUS_ENABLED
                        || (int) $product->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE
                        || !in_array((int) $store->getWebsiteId(), array_map('intval', (array) $product->getWebsiteIds()), true)) {
                        continue;
                    }
                    $url = (string) $product->getUrlModel()->getUrl($product, ['_scope' => (int) $store->getId(), '_nosid' => true]);
                    if ($url !== '') {
                        $locale = (string) $scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store->getId());
                        $urls[] = [
                            'label' => (string) $store->getName(),
                            'url' => $url,
                            'language' => str_replace('_', '-', $locale),
                            'default' => $defaultView && (int) $defaultView->getId() === (int) $store->getId(),
                        ];
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            KLog::log('Could not list the storefront pages of ConfigBox product ' . $productId . ': ' . $e->getMessage(), 'warning');
        }

        return $urls;
    }

    /**
     * What Magento charges for the product itself, before ConfigBox's configuration: its final price (special, tier and group
     * prices, catalog price rules) for the customer, net, in the base currency; 0.0 when no enabled Magento product sells it.
     * The customer is ConfigBox's current one, not Magento's session: an assistant or an API client acts for a customer who
     * is signed in nowhere.
     */
    public function getHostProductPriceNet(int $cbProductId, int $quantity = 1): ?float
    {
        $objectManager = ObjectManager::getInstance();
        $user = ConfigboxUserHelper::getUser();
        $customerId = $user && !empty($user->platform_user_id) ? (int) $user->platform_user_id : 0;
        $storeId = $this->getStoreId();
        $key = $cbProductId . ':' . $quantity . ':' . $customerId . ':' . $storeId;

        if (isset($this->prices[$key])) {
            return $this->prices[$key];
        }

        // The same choice AgentOrderPlacer makes when it places the order
        $collection = $objectManager->get(CollectionFactory::class)->create();
        $collection->addAttributeToFilter('configbox_product_id', $cbProductId);
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        if ($storeId) {
            $collection->addStoreFilter($storeId);
        }
        $collection->setPageSize(1);
        $productId = (int) $collection->getFirstItem()->getId();

        $net = 0.0;

        if ($productId) {
            $groupId = GroupInterface::NOT_LOGGED_IN_ID;

            if ($customerId) {
                try {
                    $groupId = (int) $objectManager->get(CustomerRepositoryInterface::class)->getById($customerId)->getGroupId();
                } catch (NoSuchEntityException $e) {
                    // The account is gone: what anybody pays
                }
            }

            // A copy of its own: the group must not stick to the product the page is showing
            $product = clone $objectManager->get(ProductRepositoryInterface::class)->getById($productId, false, $storeId);
            $product->setCustomerGroupId($groupId);
            $product->unsetData('final_price');
            // The product alone: a cart filled earlier in this request may have left its configured option on it
            $product->setCustomOptions([]);
            $final = (float) $product->getFinalPrice($quantity);

            // Entered gross in some shops
            $net = (float) $objectManager->get(CatalogHelper::class)->getTaxPrice($product, $final, false, null, null, null, null, null, false);
        }

        return $this->prices[$key] = $net;
    }

    protected function getStoreId(): int
    {
        return (int) ObjectManager::getInstance()->get(StoreManagerInterface::class)->getStore()->getId();
    }
}
