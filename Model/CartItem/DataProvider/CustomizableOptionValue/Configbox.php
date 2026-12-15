<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Model\CartItem\DataProvider\CustomizableOptionValue;

use Magento\Catalog\Model\Product\Option;
use Magento\Framework\GraphQl\Query\Uid;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Quote\Model\Quote\Item\Option as SelectedOption;
use Magento\QuoteGraphQl\Model\CartItem\DataProvider\CustomizableOptionValue\PriceUnitLabel;
use Magento\QuoteGraphQl\Model\CartItem\DataProvider\CustomizableOptionValueInterface;
use Rovexo\Cbx\Model\Product\Option\Type\CbConfigurator;

/**
 * Exposes a ConfigBox configuration to the GraphQL storefront.
 *
 * Magento\QuoteGraphQl\...\CustomizableOptionValue\Composite dispatches on the option type and
 * throws GraphQlInputException for anything it does not know, so without this provider every
 * `cart { items { ... customizable_options } }` query against a cart holding a configured
 * product failed outright. Registered in etc/graphql/di.xml, exactly as core registers its own
 * Text/Dropdown/Multiple/File providers.
 *
 * The stored option value is the configInfo JSON that Plugin\Quote assembles at add-to-cart
 * time; CbConfigurator knows how to read it, so the price and the display text come from there
 * rather than from the (always zero) price on the option row itself.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class Configbox implements CustomizableOptionValueInterface
{
    /**
     * Option type name, mirroring core's providers so UIDs decode the same way
     */
    private const OPTION_TYPE = 'custom-option';

    /**
     * @var PriceUnitLabel
     */
    private $priceUnitLabel;

    /**
     * @var Uid
     */
    private $uidEncoder;

    /**
     * @param PriceUnitLabel $priceUnitLabel Price unit label helper
     * @param Uid            $uidEncoder     GraphQL UID encoder
     */
    public function __construct(
        PriceUnitLabel $priceUnitLabel,
        Uid $uidEncoder
    ) {
        $this->priceUnitLabel = $priceUnitLabel;
        $this->uidEncoder = $uidEncoder;
    }

    /**
     * @inheritdoc
     */
    public function getData(
        QuoteItem $cartItem,
        Option $option,
        SelectedOption $selectedOption
    ): array {
        /** @var CbConfigurator $optionTypeRenderer */
        $optionTypeRenderer = $option->groupFactory($option->getType());
        $optionTypeRenderer->setOption($option);

        $configInfoJson = (string) $selectedOption->getValue();

        // An option row carries no meaningful price of its own for a configurator — the price
        // is whatever the customer configured, so read it back out of the stored JSON.
        $priceType = $option->getPriceType() ?: 'fixed';

        return [
            [
                'id' => $selectedOption->getId(),
                'customizable_option_value_uid' => $this->uidEncoder->encode(
                    self::OPTION_TYPE . '/' . $option->getOptionId()
                ),
                'label' => '',
                // Casts because the schema declares value/price non-nullable — the getters
                // read keys out of the decoded JSON and hand back whatever is in there.
                // Plain text: GraphQL is JSON, not HTML, and the client escapes what it renders.
                // getFormattedOptionValue() is the HTML-escaped form for pages and mails.
                'value' => (string) $optionTypeRenderer->getPlainOptionValue($configInfoJson),
                'price' => [
                    'type' => strtoupper($priceType),
                    'units' => $this->priceUnitLabel->getData($priceType),
                    'value' => (float) $optionTypeRenderer->getOptionPrice($configInfoJson, 0.0),
                ],
            ],
        ];
    }
}
