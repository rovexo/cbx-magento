<?php

namespace Rovexo\Cbx\Model\Product\Option\Type;

use Exception;
use KenedoModel;
use Magento\Catalog\Model\Product\Option\Type\DefaultType;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

/**
 * Class CbConfigurator
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CbConfigurator extends DefaultType
{
    protected $_scopeConfig;

    /**
     * CbConfigurator constructor.
     *
     * @param Session              $checkoutSession Session object
     * @param ScopeConfigInterface $scopeConfig     ScopeConfig object
     * @param array                $data            Data array
     */
    public function __construct(
        Session $checkoutSession,
        ScopeConfigInterface $scopeConfig,
        array $data = []
    ) {
        $this->_scopeConfig = $scopeConfig;
        parent::__construct($checkoutSession, $scopeConfig, $data);
    }

    /**
     * Get option price
     *
     * @param string $configInfoJson config info as JSON
     * @param float  $basePrice      Base price
     *
     * @return float
     * @throws Exception
     */
    public function getOptionPrice($configInfoJson, $basePrice)
    {
        $configInfo = json_decode((string) $configInfoJson, true);

        if (!is_array($configInfo)) {
            return 0.0;
        }

        $includingTax = (bool) $this->_scopeConfig->getValue(
            'tax/calculation/price_includes_tax',
            ScopeInterface::SCOPE_STORE
        );

        // The figure stored with the line, in the base currency: Magento converts it itself. On the storefront the line
        // is brought up to date before every collect (Observer\RefreshConfigboxLines), so it is what ConfigBox prices now
        // for the customer signed in; an AI agent's order from a quote keeps the quote's. Lines of older versions stored
        // only the figure in the visitor's currency.
        if ($includingTax) {
            return (float) ($configInfo['baseTotalGross'] ?? $configInfo['totalGross'] ?? 0);
        }

        return (float) ($configInfo['baseTotalNet'] ?? $configInfo['totalNet'] ?? 0);
    }

    /**
     * Get option SKU
     *
     * @param string $configInfoJson  Configuration Info as JSON string
     * @param string $skuDelimiter    SKU delimiter
     *
     * @return string
     */
    public function getOptionSku($configInfoJson, $skuDelimiter)
    {
        $configInfo = json_decode($configInfoJson, true);
        $sku = implode($skuDelimiter, $configInfo['skus']);
        return $sku;
    }

    /**
     * Validate user input for option
     *
     * @param array $allOptions Array of all options
     *
     * @return $this
     */
    public function validateUserValue($allOptions)
    {
        if (!$this->getSkipCheckRequiredOption()) {
            $optionId = $this->getOption()->getId();
            $configInfo = json_decode($allOptions[$optionId], true);

            if (!isset($configInfo) || !isset($configInfo['position_id'])) {
                $this->setData('is_valid', false);
                throw new LocalizedException(
                    __('Please make a selection for all required selections')
                );
            }

            $model = KenedoModel::getModel('ConfigboxModelCartposition');
            $model->setId($configInfo['position_id'], false);
            $missing = $model->getMissingSelections();

            if (!empty($missing)) {
                $this->setData('is_valid', false);

                $missingQuestions = [];
                foreach ($missing as $missingElement) {
                    $missingQuestions[] = \KText::_($missingElement['title']);
                }

                $msg = 'Before finishing the configuration you have to make a choice for these required elements:';
                $errorMessage = \KText::_($msg);
                $errorMessage .= implode(', ', $missingQuestions);
                throw new LocalizedException(new \Magento\Framework\Phrase($errorMessage));
            }

            // A product the product builder has not released cannot be bought (ConfigboxDraftVisibility, CBX 4.1). The
            // product is the position's, not what the buy request says.
            if (class_exists('ConfigboxDraftVisibility')) {
                $position = $model->getPosition((int) $configInfo['position_id']);
                try {
                    \ConfigboxDraftVisibility::assertReleased($position ? (int) $position->prod_id : 0);
                } catch (\KenedoValidationException $e) {
                    $this->setData('is_valid', false);
                    throw new LocalizedException(new \Magento\Framework\Phrase($e->getMessage()), $e);
                }
            }
        }

        $this->setData('is_valid', true);
        return $this;
    }

    /**
     * Set request
     *
     * @param DataObject $buyRequest Buyrequest object
     *
     * @return $this
     */
    public function setRequest($buyRequest)
    {
        $optionId = $this->getOption()->getId();
        $options = $buyRequest->getData('options');
        $this->setData('user_value', $options[$optionId]);
        return $this;
    }

    /**
     * Prepare the configuration text display in the cart page
     *
     * @return mixed Prepared option value
     */
    public function prepareForCart()
    {
        return $this->getData('user_value');
    }

    /**
     * Prepare option value
     *
     * @param string $optionValue Option value
     *
     * @return string|null
     */
    public function prepareOptionValueForRequest($optionValue)
    {
        return $optionValue;
    }

    /**
     * Get printable option value
     *
     * @param string $value Value
     *
     * @return string
     */
    public function getPrintableOptionValue($value)
    {
        return $this->getFormattedOptionValue($value);
    }

    /**
     * The configuration text as HTML, for every page and mail that shows the option: cart, mini cart,
     * checkout, customer and admin order views, and the order, invoice, shipment and credit memo
     * e-mails.
     *
     * Magento's contract treats the formatted option value as HTML: its own text option returns
     * escapeHtml() here, and the e-mail templates print it with nl2br() under @noEscape. The stored
     * text is the customer's own answers, verbatim (a text question takes anything), so it is
     * escaped here - at render time, which also covers quotes and orders stored before this.
     * Before, a guest's answer like <a href=...> or <img onerror=...> reached the order confirmation
     * and the store's copy as markup.
     *
     * A store's overrideGetFormattedOptionValue() answers HTML on its own responsibility and is not
     * escaped: it must escape whatever customer input it prints.
     *
     * @param string $configInfoJson
     *
     * @return string
     */
    public function getFormattedOptionValue($configInfoJson)
    {
        $configInfo = json_decode((string) $configInfoJson, true);

        if (function_exists('overrideGetFormattedOptionValue')) {
            $response = overrideGetFormattedOptionValue($configInfo);
            if ($response !== null) {
                return $response;
            }
        }

        return htmlspecialchars($this->getPlainOptionValue($configInfoJson), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The configuration is shown whole, not cut at 55 characters: Magento truncates an option's text on the customer's
     * order pages and in the cart unless the option type has its own view. A configuration is a list of every answer and
     * nearly always longer than that - the customer saw "Material: Pine, Your wishes: please leave 3 mm at the ..."
     * with the rest in a hover tooltip. Orders keep the flag they were placed with (product_options), so this applies to
     * orders placed from now on.
     *
     * @return bool
     */
    public function isCustomizedView()
    {
        return true;
    }

    /**
     * The whole configuration text, HTML-escaped (getFormattedOptionValue()), from the stored configuration where the
     * option carries it, else the text formatted when the line was stored (already escaped).
     *
     * @param array $optionInfo
     *
     * @return string
     */
    public function getCustomizedView($optionInfo)
    {
        if (is_array($optionInfo) && isset($optionInfo['option_value']) && is_string($optionInfo['option_value'])) {
            return $this->getFormattedOptionValue($optionInfo['option_value']);
        }

        return (string) (is_array($optionInfo) ? ($optionInfo['value'] ?? '') : $optionInfo);
    }

    /**
     * The configuration text as plain text, unescaped - for consumers that are not HTML (GraphQL's
     * cart item value). Never print it into a page or mail without escaping.
     *
     * @param string $configInfoJson
     *
     * @return string
     */
    public function getPlainOptionValue($configInfoJson)
    {
        $configInfo = json_decode((string) $configInfoJson, true);

        return (is_array($configInfo) && isset($configInfo['formattedOptionValue'])) ? (string) $configInfo['formattedOptionValue'] : '';
    }
}
