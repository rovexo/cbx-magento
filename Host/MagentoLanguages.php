<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KenedoLanguageHelper;
use KenedoObject;
use Locale;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State;
use Magento\Framework\Locale\Bundle\LanguageBundle;
use Magento\Framework\Locale\Bundle\RegionBundle;
use Magento\Framework\Locale\Resolver;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Rovexo\CbxCore\Framework\Platform\Languages;

/**
 * The languages of Magento: one for each store view's locale (general/locale/code), named by its tag. The tag is also the part of
 * an address that stands for it.
 */
class MagentoLanguages implements Languages
{
    public function getLanguageTag(): string
    {
        $locale = (string) $this->get(StoreInterface::class)->getLocaleCode();

        if ($locale === '') {
            $locale = (string) $this->get(Resolver::class)->getLocale();
        }

        if ($locale === '') {
            $locale = (string) $this->get(Resolver::class)->getDefaultLocale();
        }

        return \str_replace('_', '-', $locale);
    }

    /**
     * The signed-in admin's "Interface Locale", as for Magento's own screens. Where CBX does not have that language of the country
     * (de-AT), the same language of another country (de-DE).
     */
    public function getBackOfficeLanguageTag(): string
    {
        if ($this->get(State::class)->getAreaCode() !== 'adminhtml') {
            return '';
        }

        // The interface, not Resolver: in the back office it stands for the resolver that knows the admin, the class itself only
        // ever says the store's language
        $languageTag = \str_replace('_', '-', (string) $this->get(ResolverInterface::class)->getLocale());
        $activeTags = KenedoLanguageHelper::getActiveLanguageTags();

        if ($languageTag === '' || \in_array($languageTag, $activeTags, true)) {
            return $languageTag;
        }

        foreach ($activeTags as $activeTag) {
            if (\strtok($activeTag, '-') === \strtok($languageTag, '-')) {
                return $activeTag;
            }
        }

        return '';
    }

    public function getLanguageUrlCode(?string $languageTag = null): ?string
    {
        $languages = $this->getLanguages();
        $language = $languages[($languageTag === null || $languageTag === '') ? $this->getLanguageTag() : $languageTag] ?? null;

        return ($language !== null && (string) $language->urlCode !== '') ? (string) $language->urlCode : null;
    }

    public function getLanguages(): array
    {
        $scopeConfig = $this->get(ScopeConfigInterface::class);
        $languages = [];

        foreach ($this->get(StoreManagerInterface::class)->getStores() as $store) {
            $tag = \str_replace('_', '-', (string) $scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store->getStoreId()));

            if (isset($languages[$tag])) {
                continue;
            }

            $allLanguages = (new LanguageBundle())->get($tag)['Languages'];
            $allCountries = (new RegionBundle())->get($tag)['Countries'];
            $label = $allLanguages[Locale::getPrimaryLanguage($tag)] . ' (' . $allCountries[Locale::getRegion($tag)] . ')';

            $languages[$tag] = new KenedoObject(['tag' => $tag, 'label' => $label, 'urlCode' => $tag]);
        }

        return $languages;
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
