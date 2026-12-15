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
        $configInfo = json_decode($configInfoJson, true);

        $includingTax = $this->_scopeConfig->getValue(
            'tax/calculation/price_includes_tax',
            ScopeInterface::SCOPE_STORE
        );

        if ($includingTax) {
            $price = $configInfo['totalGross'];
        } else {
            $price = $configInfo['totalNet'];
        }

        return $price;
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
