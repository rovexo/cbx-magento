<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KLog;
use KText;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\UrlInterface;
use Rovexo\Cbx\Model\HostOrder\AgentOrderPlacer;
use Rovexo\Cbx\Model\HostOrder\DashboardStats;
use Rovexo\Cbx\Model\HostOrder\MirrorSync;
use Rovexo\Cbx\Model\Punchout\SessionCart;
use Rovexo\CbxCore\Framework\Platform\HostOrders;
use stdClass;
use Throwable;

/**
 * Magento's orders for CBX: the cart a quote's lines go into, the order an assistant's accepted quote becomes, the mirror's
 * changes and cancellation, and the figures of the dashboard, which counts Magento's orders with a configured item.
 */
class MagentoHostOrders implements HostOrders
{
    /** Puts the lines of a CBX cart into this browser's Magento cart ("Copy into a new quote"); false when the module cannot. */
    public function fillHostCart(int $cbCartId): bool
    {
        $cart = $this->getPunchoutHostCart();
        if (!$cart || !\method_exists($cart, 'fill')) {
            return false;
        }

        $cart->fill($cbCartId);

        return true;
    }

    /** Magento's cart page in the current store view; '' when the URL builder is not there. */
    public function getHostCartUrl(): string
    {
        try {
            return (string) ObjectManager::getInstance()->get(UrlInterface::class)->getUrl('checkout/cart');
        } catch (Throwable $e) {
            KLog::log('Could not build the Magento cart URL: ' . $e->getMessage(), 'warning');

            return '';
        }
    }

    /** The Magento cart of a PunchOut session */
    public function getPunchoutHostCart(): ?object
    {
        return ObjectManager::getInstance()->get(SessionCart::class);
    }

    public function checkHostOrderForQuote(int $quoteId, int $partyId): void
    {
        $this->getAgentOrderPlacer()->check($quoteId, $partyId);
    }

    public function previewHostOrder(object $quote, ?array $lines, int $partyId): array
    {
        return (array) $this->getAgentOrderPlacer()->preview($quote, $lines, $partyId);
    }

    public function placeHostOrderForQuote(int $quoteId, int $partyId): int
    {
        return (int) $this->getAgentOrderPlacer()->place($quoteId, $partyId);
    }

    public function getHostOrderAccount(): ?array
    {
        $account = $this->getAgentOrderPlacer()->getLastAccount();

        return \is_array($account) && $account !== [] ? $account : null;
    }

    public function updateHostOrder(string $hostOrderRef, object $update): void
    {
        $this->getHostOrderSync()->update($hostOrderRef, $update);
    }

    public function cancelHostOrder(string $hostOrderRef): void
    {
        $this->getHostOrderSync()->cancel($hostOrderRef);
    }

    /** Magento's own page of the order (its increment id); '' when there is no such order or no admin URL can be built. */
    public function getHostOrderAdminUrl(string $hostOrderRef): string
    {
        try {
            $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
            $connection = $resource->getConnection();
            $entityId = (int) $connection->fetchOne(
                $connection->select()->from($resource->getTableName('sales_order'), ['entity_id'])->where('increment_id = ?', $hostOrderRef)->limit(1)
            );

            return $entityId ? $this->getOrderViewUrl($entityId) : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    public function getHostOrderCharges(string $hostOrderRef): ?array
    {
        $charges = $this->getHostOrderSync()->getCharges($hostOrderRef);

        return \is_array($charges) ? $charges : null;
    }

    public function getHostOrderChargesByRef(array $hostOrderRefs): array
    {
        $byRef = [];
        foreach ((array) $this->getHostOrderSync()->getChargesByNumber($hostOrderRefs) as $ref => $charges) {
            if (\is_array($charges)) {
                $byRef[(string) $ref] = $charges;
            }
        }

        return $byRef;
    }

    public function getHostOrderInvoice(string $hostOrderRef): ?array
    {
        $invoice = $this->getHostOrderSync()->getInvoice($hostOrderRef);

        return \is_array($invoice) ? $invoice : null;
    }

    /** Magento's orders with a configured item: CBX's own order tables stay empty on Magento */
    public function getHostOrderKpis(string $since30, string $since60): ?object
    {
        $stats = $this->getDashboardStats();
        $kpis = new stdClass();
        $kpis->ordersLast30 = $stats->countOrders($since30);
        $kpis->ordersPrev30 = $stats->countOrders($since60, $since30);
        $kpis->netValueLast30 = $stats->netValue($since30);
        $kpis->netValuePrev30 = $stats->netValue($since60, $since30);

        return $kpis;
    }

    public function getHostOrderWeeklyCounts(string $since): array
    {
        $counts = [];
        foreach ((array) $this->getDashboardStats()->weeklyCounts($since) as $week => $count) {
            $counts[(int) $week] = (int) $count;
        }

        return $counts;
    }

    /** The latest Magento orders with a configured item, as the dashboard's list reads them, each linking to Magento's order view */
    public function getHostRecentOrders(int $limit): array
    {
        $orders = [];
        foreach ($this->getDashboardStats()->recent($limit) as $row) {
            $order = new stdClass();
            $order->id = $row['entityId'];
            $order->number = $row['number'];
            try {
                $order->url = $this->getOrderViewUrl((int) $row['entityId']);
            } catch (Throwable $e) {
                $order->url = '';
            }
            $order->created_on = $row['createdOn'];
            $order->statusCodeString = $row['statusLabel'];
            $order->customerDisplayName = $row['customerName'] !== '' ? $row['customerName'] : KText::_('No customer data');
            $order->netTotal = $row['netTotal'];
            $orders[] = $order;
        }

        return $orders;
    }

    /** The offline payment methods an assistant's order may be paid with, code => title */
    public function getHostAgentPaymentMethods(): array
    {
        return $this->toStringMap($this->getAgentOrderPlacer()->getPaymentMethods());
    }

    /** The active shipping methods, carrier_method => "Carrier - Method" */
    public function getHostAgentShippingMethods(): array
    {
        return $this->toStringMap($this->getAgentOrderPlacer()->getShippingMethods());
    }

    /** Where Magento keeps a file a customer uploaded with a configuration: table => column */
    public function getUploadDocumentSources(): array
    {
        return [
            '#__sales_order_item' => 'product_options',
            '#__quote_item_option' => 'value',
        ];
    }

    protected function getOrderViewUrl(int $entityId): string
    {
        return (string) ObjectManager::getInstance()->get(BackendUrl::class)->getUrl('sales/order/view', ['order_id' => $entityId]);
    }

    protected function getAgentOrderPlacer(): AgentOrderPlacer
    {
        return ObjectManager::getInstance()->get(AgentOrderPlacer::class);
    }

    protected function getHostOrderSync(): MirrorSync
    {
        return ObjectManager::getInstance()->get(MirrorSync::class);
    }

    protected function getDashboardStats(): DashboardStats
    {
        return ObjectManager::getInstance()->get(DashboardStats::class);
    }

    /**
     * @param mixed $list
     * @return array<string, string>
     */
    protected function toStringMap($list): array
    {
        $map = [];
        foreach ((array) $list as $key => $value) {
            $map[(string) $key] = (string) $value;
        }

        return $map;
    }
}
