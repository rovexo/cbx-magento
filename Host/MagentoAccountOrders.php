<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address\Renderer as AddressRenderer;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Tax\Model\Config as TaxConfig;
use Rovexo\Cbx\Model\ConfigurationCode\LineCodes;
use Rovexo\Cbx\Plugin\Sales\ColleagueOrderView;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Customer\AccountOrders\AccountOrder;
use Rovexo\CbxCore\Customer\AccountOrders\AccountOrderDetail;
use Rovexo\CbxCore\Customer\AccountOrders\AccountOrderFilter;
use Rovexo\CbxCore\Customer\AccountOrders\AccountOrders;
use Rovexo\CbxCore\Framework\Platform\HostAccountOrders;
use Throwable;

/**
 * Magento's orders of customer accounts, for the customer area's Orders tab. The orders Magento's own "My Orders"
 * lists: those of the accounts asked for, in a status visible on the storefront (Sales > Order Status), the newest
 * first. A guest's order has no customer and is never among them.
 *
 * The order's page in the frame is Magento's own sales/order/view with cbx_frame=1: Magento shows it to the account
 * that ordered, and Plugin\Sales\ColleagueOrderView lets a colleague of the same ConfigBox company see it there too.
 */
class MagentoAccountOrders implements HostAccountOrders
{
    public function getAccountOrders(array $hostUserIds, AccountOrderFilter $filter, int $limit, int $offset): array
    {
        $collection = $this->collection($hostUserIds, $filter);
        if ($collection === null || $limit <= 0) {
            return [];
        }

        $collection->setOrder('main_table.created_at', 'DESC')->setOrder('main_table.entity_id', 'DESC');
        $collection->getSelect()->limit($limit, max(0, $offset));

        $orders = [];
        foreach ($collection as $order) {
            $orders[] = $this->toAccountOrder($order);
        }

        return $orders;
    }

    public function countAccountOrders(array $hostUserIds, AccountOrderFilter $filter): int
    {
        $collection = $this->collection($hostUserIds, $filter);

        return ($collection !== null) ? (int) $collection->getSize() : 0;
    }

    public function getAccountOrder(string $hostOrderRef, array $hostUserIds): ?AccountOrder
    {
        $order = $this->load($hostOrderRef, $hostUserIds);

        return ($order !== null) ? $this->toAccountOrder($order) : null;
    }

    public function getAccountOrderDetail(string $hostOrderRef, array $hostUserIds): ?AccountOrderDetail
    {
        $order = $this->load($hostOrderRef, $hostUserIds);
        if ($order === null) {
            return null;
        }

        return new AccountOrderDetail(
            $this->toAccountOrder($order),
            $this->linesOf($order),
            $this->totalsOf($order),
            $this->addressLines($order->getBillingAddress()),
            $order->getIsVirtual() ? [] : $this->addressLines($order->getShippingAddress()),
            $this->paymentTitle($order),
            $order->getIsVirtual() ? '' : (string) $order->getShippingDescription(),
            $this->shipmentsOf($order),
            $this->invoicesOf($order),
            $this->commentsOf($order)
        );
    }

    public function getAccountOrderStatuses(): array
    {
        $config = $this->get(OrderConfig::class);
        $statuses = [];
        foreach ($config->getVisibleOnFrontStatuses() as $code) {
            $statuses[(string) $code] = (string) ($config->getStatusFrontendLabel((string) $code) ?? $code);
        }

        return $statuses;
    }

    public function getAccountOrdersPageUrl(): string
    {
        return $this->get(UrlInterface::class)->getUrl('sales/order/history');
    }

    public function canShowHostOrderView(string $hostOrderRef, int $viewerHostUserId): bool
    {
        $order = $this->load($hostOrderRef, null);
        if ($order === null || $viewerHostUserId <= 0) {
            return false;
        }

        $owner = (int) $order->getCustomerId();
        if ($owner === $viewerHostUserId) {
            return true;
        }

        // A colleague's: Magento's page shows it only with the module's plugin, which asks the same rule
        return Cbx::get(AccountOrders::class)->areColleagues($viewerHostUserId, $owner);
    }

    /**
     * @param list<int> $hostUserIds
     */
    protected function collection(array $hostUserIds, AccountOrderFilter $filter): ?OrderCollection
    {
        $ids = array_values(array_filter(array_map('intval', $hostUserIds), static fn (int $id): bool => $id > 0));
        $visible = array_map('strval', (array) $this->get(OrderConfig::class)->getVisibleOnFrontStatuses());

        if (!$ids || !$visible) {
            return null;
        }

        /** @var OrderCollection $collection */
        $collection = $this->get(OrderCollectionFactory::class)->create();
        $collection->addFieldToFilter('main_table.customer_id', ['in' => $ids]);
        $collection->addFieldToFilter('main_table.status', ['in' => ($filter->status !== '' && \in_array($filter->status, $visible, true)) ? [$filter->status] : $visible]);
        $collection->getSelect()->joinLeft(
            ['cbx_payment' => $collection->getTable('sales_order_payment')],
            'cbx_payment.parent_id = main_table.entity_id',
            ['cbx_po_number' => 'po_number']
        );

        if ($filter->query !== '') {
            $like = '%' . addcslashes($filter->query, '%_\\') . '%';
            $db = $collection->getConnection();
            $collection->getSelect()->where(
                $db->quoteInto('main_table.increment_id LIKE ?', $like) . ' OR ' . $db->quoteInto('cbx_payment.po_number LIKE ?', $like)
            );
        }

        return $collection;
    }

    /**
     * @param list<int>|null $hostUserIds null: whoever's it is
     */
    protected function load(string $hostOrderRef, ?array $hostUserIds): ?Order
    {
        $hostOrderRef = trim($hostOrderRef);
        if ($hostOrderRef === '') {
            return null;
        }

        if ($hostUserIds === null) {
            /** @var OrderCollection $collection */
            $collection = $this->get(OrderCollectionFactory::class)->create();
            $collection->addFieldToFilter('main_table.status', ['in' => array_map('strval', (array) $this->get(OrderConfig::class)->getVisibleOnFrontStatuses())]);
        } else {
            $collection = $this->collection($hostUserIds, new AccountOrderFilter());
            if ($collection === null) {
                return null;
            }
        }

        $collection->addFieldToFilter('main_table.increment_id', $hostOrderRef)->setPageSize(1);
        $order = $collection->getFirstItem();

        return ($order instanceof Order && $order->getId()) ? $order : null;
    }

    protected function toAccountOrder(Order $order): AccountOrder
    {
        $name = trim((string) $order->getCustomerFirstname() . ' ' . (string) $order->getCustomerLastname());

        return new AccountOrder(
            (string) $order->getIncrementId(),
            (string) $order->getCreatedAt(),
            (string) $order->getStatus(),
            (string) ($order->getFrontendStatusLabel() ?: $order->getStatus()),
            (float) $order->getGrandTotal(),
            $this->money($order, $order->getGrandTotal()),
            (string) $order->getOrderCurrencyCode(),
            (int) $order->getCustomerId(),
            $name !== '' ? $name : (string) $order->getCustomerEmail(),
            $this->get(UrlInterface::class)->getUrl('sales/order/view', [
                'order_id' => (int) $order->getId(),
                '_query' => [ColleagueOrderView::FRAME_PARAMETER => 1],
            ]),
            (string) ($order->getData('cbx_po_number') ?? $order->getPayment()?->getPoNumber() ?? ''),
            (int) $order->getTotalItemCount()
        );
    }

    /**
     * @return list<array{name: string, sku: string, options: list<array{label: string, value: string}>, configurationCode: string, priceText: string, qty: float, totalText: string}>
     */
    protected function linesOf(Order $order): array
    {
        $codes = $this->get(LineCodes::class);
        $lines = [];

        foreach ($order->getAllVisibleItems() as $item) {
            $productOptions = $item->getProductOptions() ?: [];
            $options = [];
            foreach (['attributes_info', 'options', 'additional_options'] as $key) {
                foreach ((array) ($productOptions[$key] ?? []) as $option) {
                    if (!\is_array($option) || !empty($option[LineCodes::ADDITIONAL_OPTION_MARK])) {
                        continue;
                    }
                    $value = $option['print_value'] ?? $option['value'] ?? '';
                    $options[] = ['label' => $this->text($option['label'] ?? ''), 'value' => $this->text(\is_array($value) ? implode(', ', $value) : $value)];
                }
            }

            $frozen = $codes->frozenOn($item);

            $lines[] = [
                'name' => (string) $item->getName(),
                'sku' => (string) $item->getSku(),
                'options' => $options,
                'configurationCode' => ($frozen !== null && !empty($frozen['shown_to_customer'])) ? (string) $frozen['code'] : '',
                'priceText' => $this->money($order, $item->getPrice()),
                'qty' => (float) $item->getQtyOrdered(),
                'totalText' => $this->money($order, $item->getRowTotal()),
            ];
        }

        return $lines;
    }

    /**
     * The totals as Magento's own order page shows them: subtotal and shipping without tax, with tax or both, as the
     * store's tax display for orders says (Stores > Configuration > Sales > Tax > Orders, Invoices, Credit Memos), then
     * the tax and the grand total, with Magento's own labels. With "Include Tax In Order Total" on (tax/sales_display/grandtotal)
     * the grand total comes twice, as on Magento's page: without tax, then the tax, then with tax. What the grand total
     * has beyond them (fees of other extensions) is "Other charges", so the lines always add up.
     *
     * @return list<array{code: string, label: string, amountText: string}>
     */
    protected function totalsOf(Order $order): array
    {
        $store = $order->getStoreId();
        /** @var TaxConfig $display */
        $display = $this->get(TaxConfig::class);
        $subtotal = (float) $order->getSubtotal();
        $shipping = (float) $order->getShippingAmount();
        $discount = (float) $order->getDiscountAmount();
        $tax = (float) $order->getTaxAmount();
        $grand = (float) $order->getGrandTotal();
        $other = round($grand - $subtotal - $shipping - $discount - $tax, 2);
        $subtotalInclTax = (float) ($order->getSubtotalInclTax() ?: $subtotal + (float) $order->getTaxAmount() - (float) $order->getShippingTaxAmount());
        $shippingInclTax = (float) ($order->getShippingInclTax() ?: $shipping + (float) $order->getShippingTaxAmount());

        $totals = $this->bothWays($order, 'subtotal', __('Subtotal'), __('Subtotal (Excl.Tax)'), __('Subtotal (Incl.Tax)'),
            $subtotal, $subtotalInclTax, $display->displaySalesSubtotalBoth($store), $display->displaySalesSubtotalInclTax($store));
        if (!$order->getIsVirtual()) {
            $totals = array_merge($totals, $this->bothWays($order, 'shipping', __('Shipping & Handling'), __('Shipping & Handling (Excl.Tax)'),
                __('Shipping & Handling (Incl.Tax)'), $shipping, $shippingInclTax, $display->displaySalesShippingBoth($store),
                $display->displaySalesShippingInclTax($store)));
        }
        if ($discount != 0.0) {
            $totals[] = ['code' => 'discount', 'label' => (string) __('Discount'), 'amountText' => $this->money($order, $discount)];
        }
        if ($other != 0.0) {
            $totals[] = ['code' => 'other', 'label' => (string) __('Other charges'), 'amountText' => $this->money($order, $other)];
        }
        if ($grand != 0.0 && $display->displaySalesTaxWithGrandTotal($store)) {
            // Magento\Tax\Block\Sales\Order\Tax::_initGrandTotal(): the amount without tax is never below zero
            $totals[] = ['code' => 'grand_total_excl_tax', 'label' => (string) __('Grand Total (Excl.Tax)'), 'amountText' => $this->money($order, max($grand - $tax, 0))];
            $totals[] = ['code' => 'tax', 'label' => (string) __('Tax'), 'amountText' => $this->money($order, $tax)];
            $totals[] = ['code' => 'grand_total_incl_tax', 'label' => (string) __('Grand Total (Incl.Tax)'), 'amountText' => $this->money($order, $grand)];

            return $totals;
        }
        $totals[] = ['code' => 'tax', 'label' => (string) __('Tax'), 'amountText' => $this->money($order, $tax)];
        $totals[] = ['code' => 'grand_total', 'label' => (string) __('Grand Total'), 'amountText' => $this->money($order, $grand)];

        return $totals;
    }

    /**
     * One amount as the store shows it: one line without tax, one with it, or both (codes <code>_excl_tax and <code>_incl_tax).
     *
     * @return list<array{code: string, label: string, amountText: string}>
     */
    protected function bothWays(Order $order, string $code, $label, $labelExcl, $labelIncl, float $excl, float $incl, bool $both, bool $inclTax): array
    {
        if ($both) {
            return [
                ['code' => $code . '_excl_tax', 'label' => (string) $labelExcl, 'amountText' => $this->money($order, $excl)],
                ['code' => $code . '_incl_tax', 'label' => (string) $labelIncl, 'amountText' => $this->money($order, $incl)],
            ];
        }

        return [['code' => $code, 'label' => (string) $label, 'amountText' => $this->money($order, $inclTax ? $incl : $excl)]];
    }

    /**
     * @param \Magento\Sales\Model\Order\Address|null $address
     * @return list<string>
     */
    protected function addressLines($address): array
    {
        if ($address === null) {
            return [];
        }

        try {
            $text = (string) $this->get(AddressRenderer::class)->format($address, 'text');
        } catch (Throwable) {
            return [];
        }

        $lines = [];
        foreach (preg_split('/\R|<br\s*\/?>/i', $text) ?: [] as $line) {
            $line = $this->text($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    protected function paymentTitle(Order $order): string
    {
        $payment = $order->getPayment();
        if ($payment === null) {
            return '';
        }

        $title = (string) (($payment->getAdditionalInformation() ?: [])['method_title'] ?? '');
        if ($title === '') {
            try {
                $title = (string) $payment->getMethodInstance()->getTitle();
            } catch (Throwable) {
                $title = (string) $payment->getMethod();
            }
        }

        return $this->text($title);
    }

    /**
     * @return list<array{number: string, createdAt: string, tracks: list<array{title: string, number: string}>}>
     */
    protected function shipmentsOf(Order $order): array
    {
        $shipments = [];
        foreach ($order->getShipmentsCollection() ?: [] as $shipment) {
            $tracks = [];
            foreach ($shipment->getAllTracks() as $track) {
                $tracks[] = ['title' => $this->text($track->getTitle()), 'number' => $this->text($track->getTrackNumber())];
            }
            $shipments[] = ['number' => (string) $shipment->getIncrementId(), 'createdAt' => (string) $shipment->getCreatedAt(), 'tracks' => $tracks];
        }

        return $shipments;
    }

    /**
     * @return list<array{number: string, createdAt: string, totalText: string}>
     */
    protected function invoicesOf(Order $order): array
    {
        $invoices = [];
        foreach ($order->getInvoiceCollection() ?: [] as $invoice) {
            $invoices[] = ['number' => (string) $invoice->getIncrementId(), 'createdAt' => (string) $invoice->getCreatedAt(), 'totalText' => $this->money($order, $invoice->getGrandTotal())];
        }

        return $invoices;
    }

    /**
     * @return list<array{createdAt: string, text: string}> The notes Magento shows the customer
     */
    protected function commentsOf(Order $order): array
    {
        $comments = [];
        foreach ($order->getVisibleStatusHistory() as $entry) {
            $text = $this->text($entry->getComment());
            if ($text !== '') {
                $comments[] = ['createdAt' => (string) $entry->getCreatedAt(), 'text' => $text];
            }
        }

        return $comments;
    }

    /**
     * @param mixed $amount
     */
    protected function money(Order $order, $amount): string
    {
        return $this->text($order->formatPriceTxt((float) $amount));
    }

    /**
     * @param mixed $value
     */
    protected function text($value): string
    {
        return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    protected function get(string $class): object
    {
        return ObjectManager::getInstance()->get($class);
    }
}
