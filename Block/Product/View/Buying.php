<?php

namespace Rovexo\Cbx\Block\Product\View;

use Magento\Catalog\Block\Product\Context;
use Magento\Catalog\Block\Product\View\AbstractView;
use Magento\Framework\Stdlib\ArrayUtils;
use Rovexo\Cbx\Model\BuyingOptions;
use Rovexo\Cbx\Model\ComponentBoot;
use Rovexo\Cbx\Model\Prepare;

/**
 * ConfigBox's buying part of a product page (layout block cbx.product.buying): "Add to a quote" and the sentence for
 * somebody who may neither order nor ask for a quote, following ConfigboxBuyingOptions for the person viewing it.
 *
 * It is a block of its own so that a store can place it with layout XML (move it, put it in another container,
 * remove it) or change its markup in a theme (Rovexo_Cbx/templates/product/view/buying.phtml) without copying the
 * configurator's template. By default it is a child of Magento's product.info.addtocart.additional, whose template
 * prints it inside .box-tocart .actions, right under "Add to Cart". configbox/m2 finds it by data-cb-m2-buying,
 * wherever it is. See the platform guide, "Moving CBX's buttons on the product page".
 *
 * Renders nothing on a product without the ConfigBox configurator and for somebody who may not use it.
 */
class Buying extends AbstractView
{
    public const CLASS_ALONE = 'action primary cb-m2-add-to-quote';
    public const CLASS_BESIDE = 'action secondary cb-m2-add-to-quote';

    /** @var Prepare */
    protected $prepare;

    /** @var BuyingOptions */
    protected $buyingOptions;

    /** @var ComponentBoot */
    protected $componentBoot;

    /** @var object|null|false false until asked */
    protected $options = false;

    public function __construct(
        Context $context,
        ArrayUtils $arrayUtils,
        Prepare $prepare,
        BuyingOptions $buyingOptions,
        ComponentBoot $componentBoot,
        array $data = []
    ) {
        parent::__construct($context, $arrayUtils, $data);
        $this->prepare = $prepare;
        $this->buyingOptions = $buyingOptions;
        $this->componentBoot = $componentBoot;
    }

    /**
     * @return int The ConfigBox product behind the page's product, 0 for one without the configurator
     */
    public function getCbProductId(): int
    {
        $product = $this->getProduct();
        return $product ? (int) $this->prepare->getCbProductId($product->getId()) : 0;
    }

    /**
     * What the person viewing the page may do with this product (Model\BuyingOptions). The page is cached per
     * answer (Observer\BuyingOptionsContext).
     *
     * @return object|null {mayOrder, mayQuote, needsLogin, orderBlocker, quoteBlocker, blockedMessage}; null where
     *                     the block shows nothing
     */
    public function getBuyingOptions()
    {
        if ($this->options !== false) {
            return $this->options;
        }

        $this->options = null;
        $cbProductId = $this->getCbProductId();

        if ($cbProductId && $this->componentBoot->ensure('the buying block of a product page')
            && \ConfigboxPermissionHelper::canUseConfigurator()) {
            $this->options = $this->buyingOptions->forProduct($cbProductId);
        }

        return $this->options;
    }

    /**
     * @return string The quote button's classes: secondary beside "Add to Cart", primary where it is the only button
     */
    public function getQuoteButtonClass(): string
    {
        $options = $this->getBuyingOptions();
        return ($options && $options->mayOrder) ? static::CLASS_BESIDE : static::CLASS_ALONE;
    }

    /**
     * @param string $key   KText key, overridable in the customization folder's overrides.ini
     * @param string $default
     * @return string
     */
    public function text(string $key, string $default): string
    {
        return (string) \KText::_($key, $default);
    }

    protected function _toHtml()
    {
        return $this->getBuyingOptions() ? parent::_toHtml() : '';
    }
}
