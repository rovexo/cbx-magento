<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Composer\InstalledVersions;
use DateTimeZone;
use KLog;
use KStorage;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Module\ModuleList;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Rovexo\CbxCore\Framework\Platform\HostSettings;
use Throwable;

/**
 * What Magento says about itself: its version and the module's, the store's time zone and name, and its crypt key as the secret.
 */
class MagentoHostSettings implements HostSettings
{
    protected ?string $applicationVersion = null;
    protected ?string $timezoneName = null;

    /**
     * The release version, as the Joomla manifest and the WordPress plugin header carry theirs: the module's composer.json
     * "version". Not module.xml's setup_version, the schema version Magento records in setup_module. Then Composer's own record of
     * the installed package (a production install from a tag carries no "version" field), and only last setup_version.
     */
    public function getApplicationVersion(): string
    {
        if ($this->applicationVersion !== null && $this->applicationVersion !== '') {
            return $this->applicationVersion;
        }

        $version = '';

        try {
            $moduleDir = (string) $this->get(ComponentRegistrar::class)->getPath(ComponentRegistrar::MODULE, 'Rovexo_Cbx');
            $composerFile = ($moduleDir !== '') ? $moduleDir . '/composer.json' : '';

            if ($composerFile !== '' && \is_file($composerFile)) {
                $composer = \json_decode((string) \file_get_contents($composerFile), true);
                $version = (\is_array($composer) && !empty($composer['version'])) ? (string) $composer['version'] : '';
            }

            if ($version === '' && \class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('rovexo/cbx-magento')) {
                $version = (string) InstalledVersions::getPrettyVersion('rovexo/cbx-magento');
                // A branch checkout says dev-master or similar: no release number
                $version = (\preg_match('/^v?\d+\.\d+/', $version) === 1) ? \ltrim($version, 'v') : '';
            }
        } catch (Throwable) {
            $version = '';
        }

        if ($version === '') {
            $version = (string) ($this->get(ModuleList::class)->getOne('Rovexo_Cbx')['setup_version'] ?? '');
        }

        return $this->applicationVersion = $version;
    }

    public function getVersionShort(): string
    {
        return (string) $this->get(ProductMetadataInterface::class)->getVersion();
    }

    public function isDebugOn(): bool
    {
        return false;
    }

    /**
     * The store's time zone (general/locale/timezone); UTC where it cannot be read.
     */
    public function getSiteTimezoneName(): string
    {
        if ($this->timezoneName !== null) {
            return $this->timezoneName;
        }

        try {
            $zone = (string) $this->get(ScopeConfigInterface::class)->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE);

            if ($zone !== '') {
                new DateTimeZone($zone);

                return $this->timezoneName = $zone;
            }
        } catch (Throwable $e) {
            KLog::log('Could not read the store time zone, using UTC: ' . $e->getMessage(), 'warning');
        }

        return $this->timezoneName = 'UTC';
    }

    /**
     * The store's name (Store Information > Store Name, else the store view's name): what the setup assistant proposes while
     * Store information has none.
     */
    public function getSiteName(): string
    {
        try {
            $name = \trim((string) $this->get(ScopeConfigInterface::class)->getValue('general/store_information/name', ScopeInterface::SCOPE_STORE));

            return ($name !== '') ? $name : \trim((string) $this->get(StoreManagerInterface::class)->getStore()->getFrontendName());
        } catch (Throwable $e) {
            KLog::log('Could not read the store name: ' . $e->getMessage(), 'warning');

            return '';
        }
    }

    /**
     * Magento's crypt key from app/etc/env.php.
     */
    public function getSecret(): string
    {
        try {
            return (string) $this->get(DeploymentConfig::class)->get('crypt/key', '');
        } catch (Throwable) {
            return '';
        }
    }

    public function getAppParameters(): object
    {
        return new KStorage();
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
