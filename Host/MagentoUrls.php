<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KLog;
use KRequest;
use Magento\Backend\Model\Url as BackendUrlModel;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Customer\Model\Url as CustomerUrl;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Url;
use Magento\Framework\Url\EncoderInterface;
use Magento\Framework\Url\HostChecker;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\PageCache\Model\Config as PageCacheConfig;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Rovexo\CbxCore\Framework\Platform\Urls;
use Throwable;

/**
 * Magento's addresses. ConfigBox's pages go through the one route configbox/index/index (storefront) and configbox/admin/index
 * (back office); the configurator of a product is the page of the Magento product that carries its configbox_product_id.
 */
class MagentoUrls implements Urls
{
    /** @var array<string, string> */
    protected array $configuratorPageUrls = [];

    protected ?string $urlAdminGuide = null;

    public function getUrlBase(): string
    {
        return \rtrim((string) $this->get(StoreManagerInterface::class)->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB), '/');
    }

    /**
     * The one address of this installation, whatever store view (and domain) the request is for: the default store view's. The
     * licence belongs to it - getUrlBase() would give a shop with a domain per store view another identity on each of them.
     */
    public function getInstallationUrl(): string
    {
        $store = $this->get(StoreManagerInterface::class)->getDefaultStoreView();

        return $store ? \rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB), '/') : $this->getUrlBase();
    }

    public function getRoute(string $url, bool $encode = true, ?int $secure = null): string
    {
        if (\str_starts_with($url, 'http')) {
            return $url;
        }

        $params = [];
        $query = \parse_url($url, PHP_URL_QUERY);

        if (\is_string($query)) {
            \parse_str($query, $params);
        }

        $params['form_key'] = $this->get(FormKey::class)->getFormKey();

        // Magento's route parameters are path segments and take no arrays (te[event]=...): those go in the query
        foreach ($params as $name => $value) {
            if (\is_array($value)) {
                $params['_query'][$name] = $value;
                unset($params[$name]);
            }
        }

        if ($secure !== null) {
            $params['_secure'] = $secure;
        }

        // The ConfigBox admin page is always configbox/admin/index (etc/adminhtml/menu.xml), named, not '*/*/index': links built
        // on other admin pages (Magento's admin menu, the product edit form) must lead there too
        if ($this->isAdminArea()) {
            return (string) $this->get(BackendUrl::class)->getUrl('configbox/admin/index', $params);
        }

        if (KRequest::getVar('key')) {
            $params['key'] = KRequest::getString('key');
        }

        return (string) $this->get(UrlInterface::class)->getUrl('configbox/index/index', $params);
    }

    /**
     * A storefront address for a ConfigBox link, built from anywhere - the back office and the console included. The store view is
     * the one whose locale matches $languageTag, else the default view. Magento's frontend URL builder, never the area's own (in the
     * admin the object manager's UrlInterface is the backend one), and no form key: a mailed address outlives any session.
     */
    public function getStorefrontRoute(string $link, string $languageTag = ''): string
    {
        if (\str_starts_with($link, 'http')) {
            return $link;
        }

        $query = [];
        \parse_str((string) \parse_url($link, PHP_URL_QUERY), $query);

        if ($query === []) {
            return '';
        }

        $storeId = $this->getStoreIdForLanguage($languageTag);

        /** @var Url $url */
        $url = ObjectManager::getInstance()->create(Url::class);
        $url->setScope($storeId);

        return (string) $url->getUrl('configbox/index/index', ['_scope' => $storeId, '_nosid' => true, '_query' => $query]);
    }

    /**
     * The same route as getRoute() without the session's tokens - no form_key and no admin secret key. In the back office the
     * ConfigBox admin page's key-less address (Controller/Adminhtml/Admin/Index::_processUrlKeys() sends it on to the reader's key).
     */
    public function getShareableRoute(string $url): string
    {
        if (\str_starts_with($url, 'http')) {
            return $url;
        }

        $query = [];
        \parse_str((string) \parse_url($url, PHP_URL_QUERY), $query);
        unset($query['form_key'], $query['key']);

        try {
            if ($this->isAdminArea()) {
                return (string) $this->get(BackendUrl::class)->getUrl('configbox/admin/index', $query + ['_nosecret' => true]);
            }

            return (string) $this->get(UrlInterface::class)->getUrl('configbox/index/index', $query);
        } catch (Throwable $e) {
            KLog::log('Could not build the shareable address of "' . $url . '": ' . $e->getMessage(), 'warning');

            return '';
        }
    }

    /**
     * The back office's absolute address of a ConfigBox link, from anywhere (a mail, the console, cron), without Magento's secret
     * key: the key belongs to one admin session. The admin controller turns a key-less request that only displays a screen (a list,
     * task=edit of an existing record, the builder's openBuilder) into a redirect with the reader's own key.
     */
    public function getBackOfficeUrl(string $link): string
    {
        $query = [];
        \parse_str((string) \parse_url($link, PHP_URL_QUERY), $query);
        $query['option'] = 'com_configbox';
        $task = isset($query['task']) ? (string) $query['task'] : '';
        $isBuilderWay = ($task === 'openBuilder' && ($query['controller'] ?? null) === 'adminbuilderassistant');
        $keepTask = ($task === 'edit' && !empty($query['id']) && (int) $query['id'] > 0) || $isBuilderWay;
        unset($query['form_key'], $query['key']);

        if (!$keepTask) {
            unset($query['task']);
        }

        try {
            /** @var BackendUrlModel $url */
            $url = ObjectManager::getInstance()->create(BackendUrlModel::class);

            // The builder's way in as a query string: whoever has it adds &id=<product id> at the end, which a path of Magento's
            // route parameters does not take
            if ($isBuilderWay) {
                return (string) $url->getUrl('configbox/admin/index', ['_nosecret' => true, '_query' => $query]);
            }

            return (string) $url->getUrl('configbox/admin/index', \array_merge($query, ['_nosecret' => true]));
        } catch (Throwable $e) {
            KLog::log('Could not build the back-office address of "' . $link . '": ' . $e->getMessage(), 'warning');

            return '';
        }
    }

    /**
     * The route stays configbox/index/index (configbox/admin/index in the back office): Magento's router reads the two path
     * segments after the front name as a controller class and action, so the ConfigBox controller and task ride in the parameters.
     */
    public function getEndpointUrl(string $controllerName, string $taskName, bool $encode = false): string
    {
        $params = [
            'controller' => $controllerName,
            'task' => $taskName,
            'output_mode' => 'view_only',
            'form_key' => $this->get(FormKey::class)->getFormKey(),
        ];

        if ($this->isAdminArea()) {
            return (string) $this->get(BackendUrl::class)->getUrl('configbox/admin/index', $params);
        }

        if (KRequest::getVar('key')) {
            $params['key'] = KRequest::getString('key');
        }

        return (string) $this->get(UrlInterface::class)->getUrl('configbox/index/index', $params);
    }

    /**
     * The page of the Magento product that carries the ConfigBox product (view/frontend/layout/catalog_product_view.xml embeds the
     * configurator there); the ConfigBox route only when no enabled, visible Magento product does. The page id has no counterpart
     * on a product page and is kept for the fallback.
     */
    public function getConfiguratorPageUrl(int $productId, int $pageId = 0, bool $encode = false): string
    {
        $memoKey = $productId . ':' . $pageId . ':' . ($encode ? '1' : '0');

        if (!isset($this->configuratorPageUrls[$memoKey])) {
            $url = $this->getMappedProductUrl($productId);

            if ($url !== '') {
                $url = $encode ? \htmlspecialchars($url, ENT_QUOTES, 'UTF-8') : $url;
            } else {
                $url = $this->getRoute('index.php?option=com_configbox&view=configuratorpage&prod_id=' . $productId . '&page_id=' . $pageId, $encode);
            }

            $this->configuratorPageUrls[$memoKey] = $url;
        }

        return $this->configuratorPageUrls[$memoKey];
    }

    /**
     * /cbx-api/c/<code>, which Controller/Router.php hands on. URL_TYPE_LINK, not getUrlBase()'s URL_TYPE_WEB: it carries the
     * store code (/de/), so the link keeps the language.
     */
    public function getConfigurationShortLinkUrl(string $code): string
    {
        $base = \rtrim((string) $this->get(StoreManagerInterface::class)->getStore()->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/');

        return $base . '/cbx-api/c/' . \rawurlencode($code);
    }

    public function requestUsesHttps(): bool
    {
        return (bool) $this->get(StoreManagerInterface::class)->getStore()->isCurrentlySecure();
    }

    public function isAdminArea(): bool
    {
        return $this->getAreaCode() === 'adminhtml';
    }

    public function isSiteArea(): bool
    {
        return $this->getAreaCode() === 'frontend';
    }

    /** Stores > Configuration > General > Web > Search Engine Optimization > Use Web Server Rewrites. */
    public function isUrlRewritingOn(): ?bool
    {
        try {
            return (bool) $this->get(ScopeConfigInterface::class)->isSetFlag('web/seo/use_rewrites', ScopeInterface::SCOPE_STORE);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Any storefront GET while the full-page cache is on, except ConfigBox's own pages (configbox/index/index, kept out of the cache
     * by layout/configbox_index_index.xml). Deliberately not LayoutInterface::isCacheable(): it builds the layout, and on ConfigBox's
     * pages the view runs before loadLayout().
     */
    public function isPageSharedByCache(): bool
    {
        if ($this->isAdminArea() || \PHP_SAPI === 'cli') {
            return false;
        }

        try {
            if (!$this->get(PageCacheConfig::class)->isEnabled()) {
                return false;
            }

            $request = $this->get(RequestInterface::class);

            if (!$request->isGet() && !$request->isHead()) {
                return false;
            }

            return $request->getModuleName() !== 'configbox';
        } catch (Throwable) {
            // Cannot tell: leave the token out - the page's scripts get it on their first request
            return true;
        }
    }

    /** Magento has no menu items of CBX's. */
    public function getActiveMenuItemId(): ?int
    {
        return null;
    }

    public function hasProductListPage(int $listId): bool
    {
        return false;
    }

    public function isAddressWordTaken(string $word, string $languageTag, string $recordType, int $recordId): bool
    {
        return false;
    }

    /**
     * The storefront's sign-in page, carrying the page the visitor is on as the `referer`. A request to ConfigBox's own dispatcher is
     * a task (a POST), so the page to come back to is the one it came from: the request's Referer, when it is this store's.
     */
    public function getPlatformLoginLink(): string
    {
        try {
            $request = $this->get(RequestInterface::class);
            $isDispatcher = (\method_exists($request, 'getModuleName') && $request->getModuleName() === 'configbox');
            $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');

            if ($isDispatcher && $referer !== '' && $this->get(HostChecker::class)->isOwnOrigin($referer)) {
                $encoded = $this->get(EncoderInterface::class)->encode($referer);

                return (string) $this->get(UrlInterface::class)->getUrl('customer/account/login', ['referer' => $encoded]);
            }

            return (string) $this->get(CustomerUrl::class)->getLoginUrl();
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Magento's sign-in page, set to bring the customer back to $returnUrl (Magento's own `referer` parameter). Only an address of
     * this store is carried.
     */
    public function getPlatformLoginLinkTo(string $returnUrl): string
    {
        try {
            if ($returnUrl === '' || !$this->get(HostChecker::class)->isOwnOrigin($returnUrl)) {
                return $this->getPlatformLoginLink();
            }

            $encoded = $this->get(EncoderInterface::class)->encode($returnUrl);

            return (string) $this->get(UrlInterface::class)->getUrl('customer/account/login', ['referer' => $encoded, '_nosid' => true]);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * customer/account/create. Magento has no switch that closes registration, so this is always an address here.
     */
    public function getPlatformRegisterLink(): string
    {
        try {
            return (string) $this->get(CustomerUrl::class)->getRegisterUrl();
        } catch (Throwable) {
            return '';
        }
    }

    public function getPasswordResetLink(): string
    {
        return '';
    }

    /**
     * The admin's customer form for that customer, '' outside the admin area.
     */
    public function getPlatformUserEditUrl(int $platformUserId): string
    {
        if (!$this->isAdminArea() || $platformUserId <= 0) {
            return '';
        }

        try {
            return (string) $this->get(BackendUrl::class)->getUrl('customer/index/edit', ['id' => $platformUserId]);
        } catch (Throwable) {
            return '';
        }
    }

    public function getUserListUrl(): string
    {
        return '';
    }

    /**
     * The admin user roles, whose resource tree carries CBX's capabilities (Rovexo_Cbx::<capability>).
     */
    public function getPermissionsUrl(): string
    {
        return (string) $this->get(BackendUrl::class)->getUrl('adminhtml/user_role/index');
    }

    public function getPrivacyPolicyUrl(): string
    {
        return '';
    }

    /**
     * The current store view's home page, with the store code where the store uses one: getUrlBase() serves the default store view.
     */
    public function getStorefrontHomeUrl(): string
    {
        try {
            return \rtrim((string) $this->get(StoreManagerInterface::class)->getStore()->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/') . '/';
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * The shipped admin guide, published as lib-docs/admin-guide in the module (Magento serves only a module's view/<area>/web/),
     * through the asset repository like the other assets.
     */
    public function getUrlAdminGuide(): string
    {
        if ($this->urlAdminGuide === null) {
            $asset = $this->get(AssetRepository::class)->createAsset('Rovexo_Cbx::lib-docs/admin-guide/README.md', ['area' => 'frontend']);
            $this->urlAdminGuide = (string) \preg_replace('#/README\.md$#', '', (string) $asset->getUrl());
        }

        return $this->urlAdminGuide;
    }

    public function getWordsOfPageAddresses(): array
    {
        return [];
    }

    /**
     * The endpoint addresses are configbox/index/index; Controller/Router.php answers only CBX's interfaces under /cbx-api.
     */
    public function routesEndpointAddresses(): bool
    {
        return false;
    }

    /**
     * The storefront URL of the enabled, individually visible Magento product that carries the ConfigBox product, '' when there is
     * none (or the lookup failed - logged: a link is not worth a broken page).
     */
    public function getMappedProductUrl(int $cbProductId): string
    {
        try {
            $objectManager = ObjectManager::getInstance();
            // create(), not get(): the builder gathers filters, and a shared one would carry them to whoever asks next
            $criteria = $objectManager->create(SearchCriteriaBuilder::class);
            $criteria->addFilter('configbox_product_id', $cbProductId, 'eq');
            $criteria->addFilter('status', Status::STATUS_ENABLED, 'eq');
            $criteria->addFilter('visibility', Visibility::VISIBILITY_NOT_VISIBLE, 'neq');
            $criteria->setPageSize(1);

            foreach ($this->get(ProductRepositoryInterface::class)->getList($criteria->create())->getItems() as $product) {
                $url = (string) $product->getProductUrl();

                if ($url !== '') {
                    return $url;
                }
            }
        } catch (Throwable $e) {
            KLog::log('Could not resolve the Magento product page for ConfigBox product ' . $cbProductId . ', falling back to the ConfigBox route: ' . $e->getMessage(), 'warning');
        }

        return '';
    }

    /**
     * The active store view whose locale is the language (de-DE: de_DE), else the default store view.
     */
    public function getStoreIdForLanguage(string $languageTag): int
    {
        $storeManager = $this->get(StoreManagerInterface::class);
        $locale = \str_replace('-', '_', \trim($languageTag));

        if ($locale !== '') {
            $scopeConfig = $this->get(ScopeConfigInterface::class);

            foreach ($storeManager->getStores(false) as $store) {
                if ($store->isActive() && $scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store->getId()) === $locale) {
                    return (int) $store->getId();
                }
            }
        }

        return (int) $storeManager->getDefaultStoreView()->getId();
    }

    protected function getAreaCode(): string
    {
        try {
            return (string) $this->get(State::class)->getAreaCode();
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function get(string $class): object
    {
        return ObjectManager::getInstance()->get($class);
    }
}
