<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader;
use Magento\Framework\Module\Manager;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Store\Model\StoreManagerInterface;
use Rovexo\CbxCore\Framework\Platform\Paths;
use Rovexo\CbxCore\Framework\Platform\Urls;

/**
 * Where CBX's folders are in Magento, and their web addresses. The customization folder is the module Rovexo_CbxCustomizations'
 * view/customizations; the data folders are below pub/media/rovexo; assets are served through Magento's asset repository.
 *
 * CBX makes this class: Magento's own objects come from its object manager.
 */
class MagentoPaths implements Paths
{
    protected ?string $urlAssets = null;
    protected ?string $dirAssets = null;
    protected ?string $dirCustomization = null;
    protected ?string $dirCustomizationAssets = null;
    protected ?bool $hasCustomizationModule = null;

    /**
     * @param Urls|null $urls Null where the host asks before CBX has its services; the store's address comes from CBX's then
     */
    public function __construct(protected ?Urls $urls = null)
    {
    }

    public function getComponentDir(string $componentName = 'com_configbox'): string
    {
        // Dev layout (the cbx-magento dev site and its per-worktree site copies): the lib is a git submodule at <project root>/cbx,
        // one level above the Magento root. Resolved relative to this Magento root first: the container-wide CB_M2_COMPONENT_DIR
        // would point every worktree copy of the site back at the main checkout's lib. The kenedo folder keeps a random sibling
        // cbx/ from being taken for the lib.
        $devDir = \dirname($this->getRootDirectory()) . '/cbx';
        if (\is_dir($devDir . '/external/kenedo')) {
            return $devDir;
        }

        // For dev layouts the relative rule cannot guess
        $override = \getenv('CB_M2_COMPONENT_DIR');
        if (\is_string($override) && $override !== '' && \is_dir($override)) {
            return \rtrim($override, '/');
        }

        // Installed with Composer: vendor/rovexo/cbx-lib
        return $this->getRootDirectory() . '/vendor/rovexo/cbx-lib';
    }

    public function getRootDirectory(): string
    {
        return $this->directories()->getRoot();
    }

    public function getDirAssets(): string
    {
        return $this->dirAssets ??= $this->moduleReader()->getModuleDir(Dir::MODULE_VIEW_DIR, 'Rovexo_Cbx') . '/base/web/lib-assets';
    }

    public function getUrlAssets(): string
    {
        if ($this->urlAssets === null) {
            $url = $this->assets()->createAsset('Rovexo_Cbx::lib-assets/main.js', ['area' => 'frontend'])->getUrl();
            // The anchor file off the end only: with Magento's JS minification on, the asset is main.min.js
            $this->urlAssets = (string) \preg_replace('#/main(?:\.min)?\.js$#', '', $url);
        }

        return $this->urlAssets;
    }

    public function getUrlBaseAssets(): string
    {
        return ($this->urls ?? \Rovexo\CbxCore\Cbx::get(Urls::class))->getUrlBase();
    }

    public function getDirCache(): string
    {
        return $this->directories()->getPath(DirectoryList::CACHE);
    }

    public function getDirCustomization(): string
    {
        return $this->dirCustomization ??= $this->hasCustomizationModule()
            ? $this->moduleReader()->getModuleDir(Dir::MODULE_VIEW_DIR, 'Rovexo_CbxCustomizations') . '/customizations'
            : $this->getTmpPath();
    }

    public function getUrlCustomization(): string
    {
        return '';
    }

    public function getDirCustomizationSettings(): string
    {
        return $this->getDirCustomization() . '/settings';
    }

    public function getDirCustomizationAssets(): string
    {
        return $this->dirCustomizationAssets ??= $this->hasCustomizationModule()
            ? $this->moduleReader()->getModuleDir(Dir::MODULE_VIEW_DIR, 'Rovexo_CbxCustomizations') . '/base/web'
            : $this->getTmpPath();
    }

    public function getUrlCustomizationAssets(): string
    {
        $secure = $this->store()->getStore()->isCurrentlySecure();

        return $this->assets()->getUrlWithParams('', ['_secure' => $secure]) . '/Rovexo_CbxCustomizations';
    }

    public function getOldDirCustomization(): string
    {
        return $this->getDirCustomization();
    }

    public function getOldDirCustomizationAssets(): string
    {
        return $this->getDirCustomizationAssets();
    }

    public function getDirDataCustomer(): string
    {
        return $this->directories()->getPath(DirectoryList::MEDIA) . '/rovexo/customer';
    }

    public function getUrlDataCustomer(): string
    {
        return $this->getUrlMedia() . '/rovexo/customer';
    }

    public function getDirDataStore(): string
    {
        return $this->directories()->getPath(DirectoryList::MEDIA) . '/rovexo/store';
    }

    public function getUrlDataStore(): string
    {
        return $this->getUrlMedia() . '/rovexo/store';
    }

    public function getTmpPath(): string
    {
        return $this->madeIfMissing($this->directories()->getPath(DirectoryList::TMP));
    }

    public function getLogPath(): string
    {
        return $this->madeIfMissing($this->directories()->getPath(DirectoryList::LOG));
    }

    public function getTemplateOverridePath(string $component, string $viewName, string $templateName): string
    {
        return '';
    }

    /**
     * Magento's media address ends with a slash; trimmed, so the addresses have no '//' in them.
     */
    protected function getUrlMedia(): string
    {
        return \rtrim((string) $this->store()->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/');
    }

    protected function hasCustomizationModule(): bool
    {
        return $this->hasCustomizationModule ??= ObjectManager::getInstance()->get(Manager::class)->isEnabled('Rovexo_CbxCustomizations');
    }

    protected function madeIfMissing(string $path): string
    {
        if (!\is_dir($path)) {
            \mkdir($path, 0777, true);
        }

        return $path;
    }

    protected function directories(): DirectoryList
    {
        return ObjectManager::getInstance()->get(DirectoryList::class);
    }

    protected function moduleReader(): Reader
    {
        return ObjectManager::getInstance()->get(Reader::class);
    }

    protected function assets(): Repository
    {
        return ObjectManager::getInstance()->get(Repository::class);
    }

    protected function store(): StoreManagerInterface
    {
        return ObjectManager::getInstance()->get(StoreManagerInterface::class);
    }
}
