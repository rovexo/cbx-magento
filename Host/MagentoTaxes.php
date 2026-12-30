<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\ObjectManager;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Calculation;
use Rovexo\CbxCore\Framework\Platform\HostTaxes;

/**
 * The tax of Magento's products that sell CBX products (attribute configbox_product_id): the rate of the product's tax class, as
 * Magento shows it on the product page.
 *
 * The attributes are read straight from the catalog, not by loading the product: a load runs Magento's load events, and this
 * module's observer of them (PricesOnRequestProducts) asks CBX for the product's display data, which asks for the tax rate again -
 * before the repository has kept the product, so each price loaded it anew (930 loads and 6513 tax look-ups for one getPricing,
 * 28 Dec 2026).
 */
class MagentoTaxes implements HostTaxes
{
    /** @var array<string, float|null> By product, store view and customer, for this request */
    protected array $rates = [];

    public function isSoldAs(int $cbProductId, int $hostProductId): bool
    {
        $linked = $this->getAttribute($hostProductId, 'configbox_product_id');

        return $linked !== null && $cbProductId > 0 && (int) $linked === $cbProductId;
    }

    /**
     * The rate of the product's tax class for the visitor's account and default address, else the store's default place.
     *
     * @return float|null Percent; null for a product that is not there
     */
    public function getTaxRateOf(int $hostProductId): ?float
    {
        $store = $this->get(StoreManagerInterface::class)->getStore();
        $key = $hostProductId . ':' . $store->getId() . ':' . (int) $this->get(CustomerSession::class)->getCustomerId();

        if (!\array_key_exists($key, $this->rates)) {
            $taxClassId = $this->getAttribute($hostProductId, 'tax_class_id');

            if ($taxClassId === null) {
                $this->rates[$key] = null;
            } else {
                $calculation = $this->get(Calculation::class);
                $request = $calculation->getRateRequest(null, null, null, $store);
                $this->rates[$key] = (float) $calculation->getRate($request->setProductClassId((int) $taxClassId));
            }
        }

        return $this->rates[$key];
    }

    /**
     * One attribute of a Magento product as the current store view has it.
     *
     * @return string|null null for a product that is not there or has no value
     */
    protected function getAttribute(int $hostProductId, string $code): ?string
    {
        if ($hostProductId <= 0) {
            return null;
        }

        $storeId = (int) $this->get(StoreManagerInterface::class)->getStore()->getId();
        $value = $this->get(ProductResource::class)->getAttributeRawValue($hostProductId, $code, $storeId);

        return ($value === false || $value === null || \is_array($value)) ? null : (string) $value;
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
