<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Locale\Bundle\CurrencyBundle;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use Rovexo\CbxCore\Framework\Platform\HostPrices;
use stdClass;

/**
 * Prices and currencies are Magento's: Stores > Configuration > Sales > Tax says whether prices are entered and shown with tax,
 * and the store's base and display currencies are CBX's currencies.
 *
 * Quotes and orders are kept in the store's base currency, so both currencies carry the id 1: whatever stores "the current
 * currency" by its id stores the base currency.
 */
class MagentoPrices implements HostPrices
{
    public function arePricesEnteredNet(): bool
    {
        return !$this->getSetting('tax/calculation/price_includes_tax');
    }

    public function showsNetPrices(): bool
    {
        return (int) $this->getSetting('tax/display/type') === TaxConfig::DISPLAY_TYPE_EXCLUDING_TAX;
    }

    /**
     * @return object The store's base currency, with a rate of 1
     */
    public function getBaseCurrency(): object
    {
        return $this->make((string) $this->getStore()->getBaseCurrencyCode(), 1);
    }

    /**
     * @return object The currency the visitor is looking at, with Magento's rate from the base currency (1 when Magento has none)
     */
    public function getCurrentCurrency(): object
    {
        $store = $this->getStore();
        $code = (string) $store->getCurrentCurrencyCode();
        $rates = $this->get(Currency::class)->getCurrencyRates($store->getBaseCurrencyCode(), [$code]);
        $rate = $rates[$code] ?? null;

        return $this->make($code, !empty($rate) ? $rate : 1);
    }

    /**
     * @param string $code ISO 4217
     * @param mixed $rate From the store's base currency, as Magento gives it
     */
    protected function make(string $code, mixed $rate): object
    {
        // The names of the locale's currencies: [symbol, name] by code. A ResourceBundle, which reads like an array but must not be
        // asked with isset()
        $bundle = (new CurrencyBundle())->get($this->get(ResolverInterface::class)->getLocale());
        $names = $bundle ? $bundle->get('Currencies') : null;
        $name = $names ? $names->get($code) : null;

        $currency = new stdClass();
        $currency->id = 1;
        $currency->default = 1;
        $currency->base = 1;
        $currency->title = $name ? $name->get(1) : $code;
        $currency->code = $code;
        $currency->multiplicator = $rate;
        $currency->symbol = $name ? $name->get(0) : $code;
        $currency->published = 1;
        $currency->ordering = 1;

        return $currency;
    }

    /**
     * A setting for the store the request is in.
     */
    protected function getSetting(string $path): mixed
    {
        return $this->get(ScopeConfigInterface::class)->getValue($path, ScopeInterface::SCOPE_STORE);
    }

    protected function getStore(): Store
    {
        /** @var Store */
        return $this->get(StoreManagerInterface::class)->getStore();
    }

    /**
     * Fetched when needed, never kept: bin/magento replaces the object manager.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function get(string $class): object
    {
        return ObjectManager::getInstance()->get($class);
    }
}
