<?php

namespace Rovexo\Cbx\Model\ConfigurationCode;

use Magento\Quote\Model\Quote\Item\AbstractItem as QuoteItem;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use Psr\Log\LoggerInterface;
use Rovexo\Cbx\Model\ComponentBoot;
use Throwable;

/**
 * Configuration codes on Magento's own cart lines and order items. ConfigBox makes the codes
 * (ConfigboxConfigurationCodes, component helpers/configurationcodes.php); this class only carries them into Magento.
 *
 * - Cart, mini cart and checkout: the line's code as an option row "Configuration code", while ConfigBox's setting
 *   "Show the configuration code to customers" (show_configuration_code) is on.
 * - Order: when Magento's order is placed, each ConfigBox line gets the code ConfigBox makes for a document, frozen on the
 *   order item, as Joomla and WordPress freeze it on their order lines. It is kept in product_options under
 *   PRODUCT_OPTION_KEY (code, problem, problem_at - the columns ConfigboxConfigurationCodes::getDocumentColumns() gives).
 *   If customers may see codes at that moment it is also an additional option, so Magento's own pages, PDFs and e-mails
 *   show it to the customer. Staff always see it on Magento's admin order (Plugin\Sales\AdminOrderItemConfigurationCode).
 * - An order made of an accepted ConfigBox quote (Model\HostOrder\AgentOrderPlacer) takes the quote line's code: the same
 *   document, so no second code.
 * - No code never stops an order. Staff see why there is none; there is no "Generate the code again" on Magento's order
 *   (Martin, 2026-12-25).
 *
 * Customization: a store changes or replaces what goes onto the order item in the ConfigBox event
 * onConfigboxHostOrderLineCode(&$columns, $orderItem, $configInfo) - $columns as described above, plus `shown_to_customer`.
 * The class is no `final` and its methods are protected, so a store may also put its own in place with a DI preference.
 */
class LineCodes
{
    /** The order item's product_options key ConfigBox's frozen code is kept under. */
    const PRODUCT_OPTION_KEY = 'cbx_configuration_code';

    /** Marks the additional option this class adds, so it is replaced rather than repeated (a reorder copies them). */
    const ADDITIONAL_OPTION_MARK = 'cbx_configuration_code';

    /** @var ComponentBoot */
    protected $boot;

    /** @var LoggerInterface */
    protected $logger;

    /**
     * @param ComponentBoot   $boot
     * @param LoggerInterface $logger
     */
    public function __construct(ComponentBoot $boot, LoggerInterface $logger)
    {
        $this->boot = $boot;
        $this->logger = $logger;
    }

    /**
     * The ConfigBox configuration a cart line or order item carries, as its option keeps it.
     *
     * @param QuoteItem|OrderItem $item
     * @return array|null position_id, prod_id, selections, ... - null for a line that is no ConfigBox configuration
     */
    public function configInfoOf($item)
    {
        if ($item instanceof OrderItem) {
            foreach ((array) (($item->getProductOptions() ?: [])['options'] ?? []) as $option) {
                if (is_array($option) && ($option['option_type'] ?? '') === 'configbox') {
                    $configInfo = json_decode((string) ($option['option_value'] ?? ''), true);
                    return is_array($configInfo) ? $configInfo : null;
                }
            }
            return null;
        }

        foreach ((array) $item->getOptions() as $option) {
            $value = (string) $option->getValue();
            if (strpos((string) $option->getCode(), 'option_') !== 0 || strpos($value, '"prod_id"') === false) {
                continue;
            }
            $configInfo = json_decode($value, true);
            if (is_array($configInfo) && (!empty($configInfo['position_id']) || !empty($configInfo['cbx_quote_line_id']))) {
                return $configInfo;
            }
        }

        return null;
    }

    /**
     * Whether customers see configuration codes now (ConfigBox's setting show_configuration_code).
     *
     * @return bool
     */
    public function shownToCustomers()
    {
        return class_exists('CbSettings', false) && \CbSettings::getInstance()->get('show_configuration_code') == '1';
    }

    /**
     * The label of the code's row, in the language ConfigBox speaks in this request.
     *
     * @return string
     */
    public function label()
    {
        return \KText::_('COMMERCE2_PDF_CONFIGURATION_CODE', 'Configuration code');
    }

    /**
     * A cart line's code as it stands: made, or taken from where ConfigBox keeps it, as ConfigBox's own cart does.
     *
     * @param QuoteItem $item
     * @return string '' for none (yet), and for every line that is no ConfigBox configuration
     */
    public function forCartItem(QuoteItem $item)
    {
        $configInfo = $this->configInfoOf($item);

        if (!$configInfo || !$this->boot->ensure('the configuration code of a cart line (shown without it)')) {
            return '';
        }

        try {
            if (!empty($configInfo['cbx_quote_line_id'])) {
                return (string) ($this->quoteLineColumns((int) $configInfo['cbx_quote_line_id'])['configuration_code'] ?? '');
            }
            $position = $this->position($configInfo, (float) $item->getQty());
            \ConfigboxConfigurationCodes::applyToCart((object) ['positions' => [$position]]);
            return (string) $position->configurationCode;
        } catch (Throwable $e) {
            $this->logger->warning('ConfigBox: the configuration code of a cart line: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * Before Magento's order is saved: freezes each ConfigBox line's code on its order item. Asks a code's generator
     * again if it failed in the cart (ConfigboxConfigurationCodes::prepareForDocument()). Never throws: no code never
     * stops an order.
     *
     * @param Order $order
     */
    public function freezeOnOrder(Order $order)
    {
        foreach ($order->getAllItems() as $orderItem) {

            if ($orderItem->getParentItemId() || $orderItem->getParentItem()) {
                continue;
            }

            $configInfo = $this->configInfoOf($orderItem);

            if (!$configInfo || !$this->boot->ensure('the configuration code of an order line (the order goes without it)')) {
                continue;
            }

            try {
                if (!empty($configInfo['cbx_quote_line_id'])) {
                    $columns = $this->quoteLineColumns((int) $configInfo['cbx_quote_line_id']);
                }
                else {
                    $position = $this->position($configInfo, (float) $orderItem->getQtyOrdered());
                    \ConfigboxConfigurationCodes::prepareForDocument([$position]);
                    $columns = \ConfigboxConfigurationCodes::getDocumentColumns($position);
                }

                $columns = [
                    'code'       => (string) ($columns['configuration_code'] ?? ''),
                    'problem'    => (string) ($columns['configuration_code_problem'] ?? ''),
                    'problem_at' => (string) ($columns['configuration_code_problem_at'] ?? ''),
                ];
                $columns['shown_to_customer'] = ($columns['code'] !== '' && $this->shownToCustomers());

                \KenedoObserver::triggerEvent('onConfigboxHostOrderLineCode', [&$columns, $orderItem, $configInfo]);

                $this->writeOnto($orderItem, $columns);
            } catch (Throwable $e) {
                $this->logger->warning('ConfigBox: the configuration code of order ' . $order->getIncrementId() . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * After Magento's order is placed: a code made for a document is used up, so the next order of the same cart line
     * gets its own (ConfigboxConfigurationCodes::markUsedOnDocument()).
     *
     * @param Order $order
     */
    public function markUsed(Order $order)
    {
        foreach ($order->getAllItems() as $orderItem) {

            $configInfo = $this->configInfoOf($orderItem);

            if (!$configInfo || empty($configInfo['position_id']) || !$this->boot->ensure('marking a configuration code used')) {
                continue;
            }

            try {
                \ConfigboxConfigurationCodes::markUsedOnDocument((object) ['id' => (int) $configInfo['position_id'], 'prod_id' => (int) $configInfo['prod_id']]);
            } catch (Throwable $e) {
                $this->logger->warning('ConfigBox: marking a configuration code used: ' . $e->getMessage());
            }
        }
    }

    /**
     * What is frozen on an order item.
     *
     * @param OrderItem $orderItem
     * @return array{code: string, problem: string, problem_at: string, shown_to_customer: bool}|null null for an order item
     *                                                    without (placed before this, or no ConfigBox configuration)
     */
    public function frozenOn(OrderItem $orderItem)
    {
        $kept = ($orderItem->getProductOptions() ?: [])[self::PRODUCT_OPTION_KEY] ?? null;

        return is_array($kept) ? $kept + ['code' => '', 'problem' => '', 'problem_at' => '', 'shown_to_customer' => false] : null;
    }

    /**
     * @param OrderItem $orderItem
     * @param array     $columns
     */
    protected function writeOnto(OrderItem $orderItem, array $columns)
    {
        $options = $orderItem->getProductOptions() ?: [];
        $options[self::PRODUCT_OPTION_KEY] = $columns;

        $additional = array_values(array_filter((array) ($options['additional_options'] ?? []), function ($option) {
            return !is_array($option) || ($option[self::ADDITIONAL_OPTION_MARK] ?? false) !== true;
        }));

        if (!empty($columns['shown_to_customer']) && (string) $columns['code'] !== '') {
            $additional[] = ['label' => $this->label(), 'value' => (string) $columns['code'], self::ADDITIONAL_OPTION_MARK => true];
        }

        if ($additional) {
            $options['additional_options'] = $additional;
        } else {
            unset($options['additional_options']);
        }

        $orderItem->setProductOptions($options);
    }

    /**
     * A cart position as ConfigboxConfigurationCodes takes it.
     *
     * @param array $configInfo
     * @param float $quantity
     * @return object
     */
    protected function position(array $configInfo, $quantity)
    {
        $selections = [];
        foreach ((array) ($configInfo['selections'] ?? []) as $questionId => $selection) {
            $selections[] = (object) ['questionId' => (int) $questionId, 'selection' => (string) $selection];
        }

        return (object) [
            'id'         => (int) ($configInfo['position_id'] ?? 0),
            'prod_id'    => (int) ($configInfo['prod_id'] ?? 0),
            'quantity'   => max(1, (int) round($quantity)),
            'selections' => $selections,
        ];
    }

    /**
     * The code frozen on a ConfigBox quote line.
     *
     * @param int $lineId
     * @return array configuration_code, configuration_code_problem, configuration_code_problem_at
     */
    protected function quoteLineColumns($lineId)
    {
        $db = \KenedoPlatform::getDb();
        $db->setQuery("SELECT `configuration_code`, `configuration_code_problem`, `configuration_code_problem_at` FROM `#__cbx_quote_line` WHERE `id` = " . (int) $lineId);

        return (array) ($db->loadAssoc() ?: []);
    }
}
