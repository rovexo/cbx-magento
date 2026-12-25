<?php

namespace Rovexo\Cbx\Model\HostOrder;

use Commerce2ConvertService;
use ConfigboxCommerce2Settings;
use ConfigboxHostOrderUnavailable;
use KenedoPlatform;
use KenedoValidationException;
use KText;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Area;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Model\QuoteValidator;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Shipping\Model\Config as ShippingConfig;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Rovexo\Cbx\Model\BuyRequest\ConfigurationApplier;
use Rovexo\Cbx\Model\Quote\GroupDiscount;
use Throwable;

/**
 * Turns an accepted ConfigBox quote into a Magento order, for an AI agent's order where the store lets
 * agents place shop orders (ConfigboxCommerce2Settings::agentsMayPlaceHostOrders()), and for a purchasing
 * system's purchase order (purchaseOrdersBecomeHostOrders()) - each with its own methods. The ConfigBox
 * order is the mirror of that order: Commerce2ConvertService::convert() plus the Magento order number
 * in `host_order_ref` (migration 3.8.65). Numbers, payment, invoices, shipping and mails are Magento's.
 *
 * - THE CART is a separate, never-active Magento quote of the customer: not their shopping cart, so
 *   nothing they had in it goes into this order and their cart is still there afterwards. A crash
 *   before the order is placed leaves an inactive quote that nothing picks up.
 * - THE LINES are the quote's frozen lines - the configuration text from the quote's own rows, the
 *   price as the line's unit net (custom price). ConfigurationApplier is switched off meanwhile: it
 *   would re-price and re-render from today's product and the caller's ConfigBox session.
 * - THE DISCOUNT on the quote (the customer group's, as it was when the quote was made) becomes the
 *   order's discount (Model\Quote\GroupDiscount). The shop's cart price rules stay out of it.
 * - THE TOTALS must come out as the quote says, net and tax, before anything is placed. Another tax rate
 *   for the address refuses the order instead of changing its price. Magento's shipping charge is added on top; the answer to the agent says so.
 * - EXACTLY ONCE: the quote is claimed (`host_order_ref` = `pending:<time>:<reserved order number>`)
 *   before the order is placed. A second call finds the order; a claim left by a crash is settled by
 *   the reserved number - finished when Magento has that order, released when not.
 *
 * check() runs the same build without placing: that is what an agent is told when it accepts.
 */
class AgentOrderPlacer
{
    /** Offline methods that need nobody at the screen; anything else (cards, wallets) needs a person. */
    const OFFLINE_METHODS = ['purchaseorder', 'banktransfer', 'checkmo', 'cashondelivery'];

    /** A claim older than this, with no Magento order behind it, is from a placement that died. */
    const CLAIM_STALE_SECONDS = 120;

    /** @var QuoteFactory */
    protected $quoteFactory;
    /** @var QuoteResource */
    protected $quoteResource;
    /** @var QuoteManagement */
    protected $quoteManagement;
    /** @var CustomerRepositoryInterface */
    protected $customerRepository;
    /** @var ProductRepositoryInterface */
    protected $productRepository;
    /** @var ProductCollectionFactory */
    protected $productCollectionFactory;
    /** @var OrderCollectionFactory */
    protected $orderCollectionFactory;
    /** @var OrderRepositoryInterface */
    protected $orderRepository;
    /** @var StoreManagerInterface */
    protected $storeManager;
    /** @var Emulation */
    protected $emulation;
    /** @var PaymentHelper */
    protected $paymentHelper;
    /** @var ShippingConfig */
    protected $shippingConfig;
    /** @var ConfigurationApplier */
    protected $applier;
    /** @var QuoteValidator */
    protected $quoteValidator;
    /** @var MirrorSync */
    protected $mirrorSync;
    /** @var OrderSender */
    protected $orderSender;

    /** @var array|null The shop account of the last check or placement: customerId, email, chosenAs */
    protected $lastAccount = null;

    /**
     * Which shop account the last check or placement used, and why that one (for the agent's answer, so
     * the journal of the turn records it).
     *
     * @return array|null customerId, email, chosenAs
     */
    public function getLastAccount()
    {
        return $this->lastAccount;
    }

    public function __construct(
        QuoteFactory $quoteFactory,
        QuoteResource $quoteResource,
        QuoteManagement $quoteManagement,
        CustomerRepositoryInterface $customerRepository,
        ProductRepositoryInterface $productRepository,
        ProductCollectionFactory $productCollectionFactory,
        OrderCollectionFactory $orderCollectionFactory,
        OrderRepositoryInterface $orderRepository,
        StoreManagerInterface $storeManager,
        Emulation $emulation,
        PaymentHelper $paymentHelper,
        ShippingConfig $shippingConfig,
        ConfigurationApplier $applier,
        QuoteValidator $quoteValidator,
        MirrorSync $mirrorSync,
        OrderSender $orderSender
    ) {
        $this->quoteFactory = $quoteFactory;
        $this->quoteResource = $quoteResource;
        $this->quoteManagement = $quoteManagement;
        $this->customerRepository = $customerRepository;
        $this->productRepository = $productRepository;
        $this->productCollectionFactory = $productCollectionFactory;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->orderRepository = $orderRepository;
        $this->storeManager = $storeManager;
        $this->emulation = $emulation;
        $this->paymentHelper = $paymentHelper;
        $this->shippingConfig = $shippingConfig;
        $this->applier = $applier;
        $this->quoteValidator = $quoteValidator;
        $this->mirrorSync = $mirrorSync;
        $this->orderSender = $orderSender;
    }

    // =============================================================================================
    // Settings choices
    // =============================================================================================

    /**
     * @return string[] code => title of the enabled offline payment methods of the default store
     */
    public function getPaymentMethods()
    {
        $out = [];

        // Each known offline method asked directly: getStoreMethods() calls isAvailable() without a
        // quote, which payment extensions' plugins do not survive (PayPal's Vault plugin type-hints it).
        $storeId = (int) $this->storeManager->getDefaultStoreView()->getId();

        foreach (self::OFFLINE_METHODS as $code) {
            try {
                $method = $this->paymentHelper->getMethodInstance($code);
                if ($method->isActive($storeId) && $method->isOffline()) {
                    $method->setStore($storeId);
                    $out[$code] = (string) $method->getTitle();
                }
            } catch (Throwable $e) {
                continue;
            }
        }

        return $out;
    }

    /**
     * @return string[] carrier_method => "Carrier - Method" of the active carriers of the default store
     */
    public function getShippingMethods()
    {
        $out = [];

        try {
            $store = $this->storeManager->getDefaultStoreView();

            foreach ($this->shippingConfig->getActiveCarriers((int) $store->getId()) as $carrierCode => $carrier) {
                $carrierTitle = (string) $carrier->getConfigData('title');
                foreach ((array) $carrier->getAllowedMethods() as $methodCode => $methodTitle) {
                    $out[$carrierCode . '_' . $methodCode] = trim($carrierTitle . ' - ' . (string) $methodTitle, ' -');
                }
            }
        } catch (Throwable $e) {
            return [];
        }

        return $out;
    }

    // =============================================================================================
    // Check and place
    // =============================================================================================

    /**
     * Builds the order without placing it. Throws what stops it.
     *
     * @param int $quoteId
     * @param int $partyId
     *
     * @throws KenedoValidationException
     */
    public function check($quoteId, $partyId)
    {
        if (!ConfigboxCommerce2Settings::agentsMayPlaceHostOrders()) {
            return;
        }

        // A quote with a claim is being placed, or was: place() settles that (finishes, waits, or
        // releases) - a rebuild today must not stop it from finishing an order Magento already has.
        $db = KenedoPlatform::getDb();
        $db->setQuery("SELECT `host_order_ref` FROM `#__cbx_quote` WHERE `id` = " . (int) $quoteId);
        if ((string) $db->loadResult() !== '') {
            return;
        }

        $this->inStore($quoteId, $partyId, function (Quote $cart) {
            // Built and checked; dropped unsaved.
        });
    }

    /**
     * What the shop would charge for a quote that is not ordered yet, or for lines that are no quote yet
     * (an agent platform's open checkout, ConfigboxAgentCommerce): the same build as check(), nothing
     * saved. Throws what would stop the order.
     *
     * @param object        $quote   A cbx_quote row, or an object with the fields buildCart() reads of one (id 0)
     * @param object[]|null $lines   Lines as cbx_quote_line has them; null for the quote's own
     * @param int           $partyId
     *
     * @return array shippingNet, grandTotal (with shipping and its tax), shippingTitle - base currency
     *
     * @throws KenedoValidationException
     */
    public function preview($quote, $lines, $partyId)
    {
        return $this->inStoreOf($quote, $lines, $partyId, function (Quote $cart) {
            $address = $cart->getShippingAddress();

            return [
                'shippingNet' => (float) $address->getBaseShippingAmount() - (float) $address->getBaseShippingDiscountAmount(),
                'grandTotal' => (float) $cart->getBaseGrandTotal(),
                'shippingTitle' => (string) $address->getShippingDescription(),
            ];
        });
    }

    /**
     * Places the Magento order and makes the mirror. Exactly once per quote.
     *
     * @param int $quoteId
     * @param int $partyId
     *
     * @return int ConfigBox order id
     *
     * @throws KenedoValidationException
     */
    public function place($quoteId, $partyId)
    {
        $db = KenedoPlatform::getDb();

        $existing = $this->settleClaim($quoteId);
        if ($existing) {
            return $existing;
        }

        $token = (string) time();

        return $this->inStore($quoteId, $partyId, function (Quote $cart) use ($db, $quoteId, $token) {

            $cart->reserveOrderId();
            $reserved = (string) $cart->getReservedOrderId();

            // The claim: one placement per quote, and the reserved number to find its order by.
            $db->setPreparedQuery(
                "UPDATE `#__cbx_quote` SET `host_order_ref` = :claim WHERE `id` = :id AND `host_order_ref` IS NULL",
                ['claim' => 'pending:' . $token . ':' . $reserved, 'id' => $quoteId]
            );
            $db->query();

            if ((int) $db->getAffectedRows() !== 1) {
                throw new ConfigboxHostOrderUnavailable(KText::_('COMMERCE2_HOST_ORDER_BUSY', 'This quote is being ordered right now. Ask again in a minute to see the order.'));
            }

            try {
                $cart->setIsActive(false);
                $this->quoteResource->save($cart);

                // The way a partner with prices on request orders: let past Model\OrderBlocker.
                \Rovexo\Cbx\Model\OrderBlocker::$placingAcceptedQuote = true;
                try {
                    $order = $this->quoteManagement->submit($cart);
                } finally {
                    \Rovexo\Cbx\Model\OrderBlocker::$placingAcceptedQuote = false;
                }

                if (!$order) {
                    throw new \RuntimeException('Magento did not place the order.');
                }

                $order->setExtOrderId('cbx-quote-' . $quoteId);
                $order->addCommentToStatusHistory($this->comment($quoteId));
                $this->orderRepository->save($order);
            } catch (Throwable $e) {
                // Nothing was placed (or Magento has no order under the reserved number): release the
                // claim so the quote can be ordered again, and say why.
                if (!$this->findMagentoOrder($reserved)) {
                    $db->setPreparedQuery("UPDATE `#__cbx_quote` SET `host_order_ref` = NULL WHERE `id` = ? AND `host_order_ref` LIKE 'pending:%'", [$quoteId]);
                    $db->query();

                    // And the cart built for it: nothing else will ever pick it up.
                    if ($cart->getId()) {
                        try {
                            $this->quoteResource->delete($cart);
                        } catch (Throwable $ignored) {
                            // An inactive cart left behind does no harm.
                        }
                    }
                }
                throw $this->refusal($e);
            }

            $this->confirm($order);

            return $this->mirror($quoteId, (string) $order->getIncrementId());
        });
    }

    /**
     * Sends Magento's order confirmation where Magento did not: its observer (Magento\Quote\Observer\SubmitObserver)
     * is registered for the storefront and the APIs only, so an order placed from the back office - staff approve an AI
     * agent's order - or on the command line told the customer nothing. The sender notes on the order that it ran
     * (send_email), whether the mail is switched off, sent or queued: then there is nothing to do.
     *
     * @param Order $order
     */
    protected function confirm($order)
    {
        if ($order->getSendEmail() !== null || !$order->getCanSendNewEmailFlag()) {
            return;
        }

        try {
            $this->orderSender->send($order);
        } catch (Throwable $e) {
            // The order stands; staff can send the mail again from it
            \KLog::log('The confirmation of Magento order ' . $order->getIncrementId() . ' was not sent: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * What a claim on the quote means now: an order that is there (its mirror id), nothing (0 - go on),
     * or a placement that is still running (refused).
     *
     * @param int $quoteId
     *
     * @return int
     *
     * @throws KenedoValidationException
     */
    protected function settleClaim($quoteId)
    {
        $db = KenedoPlatform::getDb();
        $db->setQuery("SELECT `host_order_ref` FROM `#__cbx_quote` WHERE `id` = " . (int) $quoteId);
        $ref = (string) $db->loadResult();

        if ($ref === '') {
            return 0;
        }

        if (strpos($ref, 'pending:') !== 0) {
            $db->setPreparedQuery("SELECT `id` FROM `#__cbx_order` WHERE `host_order_ref` = ?", [$ref]);
            $orderId = (int) $db->loadResult();
            return $orderId ?: $this->mirror($quoteId, $ref);
        }

        list(, $since, $reserved) = array_pad(explode(':', $ref, 3), 3, '');

        if ($reserved !== '' && $this->findMagentoOrder($reserved)) {
            // Placed, and the mirror did not follow (the request died in between): finish it.
            return $this->mirror($quoteId, $reserved);
        }

        if ((time() - (int) $since) < self::CLAIM_STALE_SECONDS) {
            throw new ConfigboxHostOrderUnavailable(KText::_('COMMERCE2_HOST_ORDER_BUSY', 'This quote is being ordered right now. Ask again in a minute to see the order.'));
        }

        $db->setPreparedQuery("UPDATE `#__cbx_quote` SET `host_order_ref` = NULL WHERE `id` = :id AND `host_order_ref` = :ref", ['id' => $quoteId, 'ref' => $ref]);
        $db->query();

        return 0;
    }

    /**
     * The ConfigBox order of a placed Magento order: convert() and the Magento number on both documents.
     *
     * @param int    $quoteId
     * @param string $incrementId
     *
     * @return int
     */
    protected function mirror($quoteId, $incrementId)
    {
        $db = KenedoPlatform::getDb();

        $db->setQuery("SELECT `converted_order_id` FROM `#__cbx_quote` WHERE `id` = " . (int) $quoteId);
        $orderId = (int) $db->loadResult();

        // The way to pay is Magento's: its method code, which the order API and webhooks give as payment.providerKey.
        // Handed to the conversion, so that order.created already says it (and Magento's number).
        $method = $this->paymentMethodOf($incrementId);
        if (!$orderId) {
            $orderId = (int) Commerce2ConvertService::convert($quoteId, false, null, ['payment_provider_key' => $method, 'host_order_ref' => $incrementId]);
        }

        $db->setPreparedQuery("UPDATE `#__cbx_order` SET `host_order_ref` = :ref WHERE `id` = :id", ['ref' => $incrementId, 'id' => $orderId]);
        $db->query();

        // An order converted before (a retried placement): the way to pay, where it has none yet
        if ($method !== '') {
            $db->setPreparedQuery("UPDATE `#__cbx_order` SET `payment_provider_key` = :method WHERE `id` = :id AND (`payment_provider_key` IS NULL OR `payment_provider_key` = '')",
                ['method' => mb_substr($method, 0, 64), 'id' => $orderId]);
            $db->query();
        }
        $db->setPreparedQuery("UPDATE `#__cbx_quote` SET `host_order_ref` = :ref WHERE `id` = :id", ['ref' => $incrementId, 'id' => $quoteId]);
        $db->query();

        // The order was saved before it had a mirror: what Magento made of it by itself (a payment method
        // that invoices right away).
        $this->mirrorSync->syncNumber($incrementId);

        return $orderId;
    }

    // =============================================================================================
    // Building the cart
    // =============================================================================================

    /**
     * Builds the cart for the quote in the customer's store (frontend environment emulated, whatever
     * area the call comes from: the MCP endpoint, the admin approving, an approver in the storefront)
     * and hands it to $then.
     *
     * @param int      $quoteId
     * @param int      $partyId
     * @param callable $then
     *
     * @return mixed
     *
     * @throws KenedoValidationException
     */
    protected function inStore($quoteId, $partyId, callable $then)
    {
        $db = KenedoPlatform::getDb();
        $db->setQuery("SELECT * FROM `#__cbx_quote` WHERE `id` = " . (int) $quoteId);
        $quote = $db->loadObject();

        if (!$quote) {
            throw new KenedoValidationException('There is no quote with ID ' . (int) $quoteId . '.');
        }

        return $this->inStoreOf($quote, null, $partyId, $then);
    }

    /**
     * @param object        $quote
     * @param object[]|null $lines null for the quote's own
     * @param int           $partyId
     * @param callable      $then
     *
     * @return mixed
     *
     * @throws KenedoValidationException
     */
    protected function inStoreOf($quote, $lines, $partyId, callable $then)
    {
        $customer = $this->resolveCustomer($quote, $partyId);
        $storeId = (int) $customer->getStoreId() ?: (int) $this->storeManager->getWebsite($customer->getWebsiteId())->getDefaultStore()->getId();

        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        $previousStore = $this->storeManager->getStore()->getId();
        $this->storeManager->setCurrentStore($storeId);

        try {
            $cart = $this->buildCart($quote, $customer, $storeId, $lines);
            return $then($cart);
        } catch (KenedoValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->refusal($e);
        } finally {
            $this->storeManager->setCurrentStore($previousStore);
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    /**
     * The Magento customer the order is placed for: the person who accepts (whose agent asked), else the
     * quote's customer when that is a person with an account. A company or a sales partner's customer
     * without a shop account orders through the person.
     *
     * @param object $quote
     * @param int    $partyId
     *
     * @return CustomerInterface
     *
     * @throws KenedoValidationException
     */
    protected function resolveCustomer($quote, $partyId)
    {
        $db = KenedoPlatform::getDb();
        $candidates = [];

        // The account the agent acts for: its token is bound to it. Live while the agent asks, and kept on
        // the quote (agent_token_id) for the approval later - where $partyId is whoever asked for the
        // approval, not necessarily the person whose agent ordered.
        $agent = \ConfigboxAgentAccess::getActingAgent();
        $cbUserId = !empty($agent['cbUserId']) ? (int) $agent['cbUserId'] : 0;

        if (!$cbUserId && !empty($quote->agent_token_id)) {
            $db->setQuery("SELECT `cb_user_id` FROM `#__configbox_api_tokens` WHERE `id` = " . (int) $quote->agent_token_id);
            $cbUserId = (int) $db->loadResult();
        }

        if ($cbUserId) {
            $db->setQuery("SELECT `platform_user_id` FROM `#__configbox_users` WHERE `id` = " . $cbUserId);
            $candidates[] = [(int) $db->loadResult(), 'the account the AI agent acts for'];
        }

        // A purchasing system's order belongs to the account its PunchOut connection shops as - also when
        // somebody else at the customer approved it.
        $persons = $this->origin($quote) === 'punchout' ? [[(int) $quote->author_party_id, 'the account of the PunchOut connection']] : [];

        foreach (array_merge($persons, [[(int) $partyId, 'the accepting person'], [(int) $quote->customer_party_id, 'the quote\'s customer']]) as [$candidate, $why]) {
            if ($candidate) {
                $db->setQuery("SELECT `platform_user_id` FROM `#__cbx_party` WHERE `id` = " . $candidate);
                $candidates[] = [(int) $db->loadResult(), $why];
            }
        }

        foreach ($candidates as [$customerId, $why]) {

            if ($customerId) {
                try {
                    $customer = $this->customerRepository->getById($customerId);
                    $this->lastAccount = ['customerId' => (int) $customerId, 'email' => (string) $customer->getEmail(), 'chosenAs' => $why];
                    return $customer;
                } catch (Throwable $e) {
                    continue;
                }
            }
        }

        throw new KenedoValidationException(KText::_('COMMERCE2_HOST_ORDER_NO_ACCOUNT', 'The order cannot be placed in the shop: there is no shop account to place it for. The customer can order the quote themselves in the shop.'));
    }

    /**
     * @param object            $quote
     * @param CustomerInterface $customer
     * @param int               $storeId
     * @param object[]|null     $lines null for the quote's own
     *
     * @return Quote
     *
     * @throws KenedoValidationException
     */
    protected function buildCart($quote, CustomerInterface $customer, $storeId, $lines = null)
    {
        $store = $this->storeManager->getStore($storeId);

        if (strtoupper((string) $quote->currency) !== strtoupper((string) $store->getBaseCurrencyCode())) {
            throw new KenedoValidationException(sprintf(KText::_('COMMERCE2_HOST_ORDER_CURRENCY', 'The order cannot be placed in the shop: the quote is in %s, the shop takes orders in %s.'), $quote->currency, $store->getBaseCurrencyCode()));
        }

        if ($lines === null) {
            $db = KenedoPlatform::getDb();
            $db->setQuery("SELECT * FROM `#__cbx_quote_line` WHERE `quote_id` = " . (int) $quote->id . " ORDER BY `ordering`, `id`");
            $lines = $db->loadObjectList();
        }

        if (!$lines) {
            throw new KenedoValidationException(KText::_('COMMERCE2_HOST_ORDER_EMPTY', 'The order cannot be placed in the shop: the quote has no lines.'));
        }

        /** @var Quote $cart */
        $cart = $this->quoteFactory->create();
        $cart->setStore($store);
        $cart->setIsActive(false);
        $cart->assignCustomer($customer);
        $cart->setInventoryProcessed(false);

        // The quote's own discount, as it was frozen - not the customer group's of today.
        $cart->setData(GroupDiscount::QUOTE_DISCOUNT, (float) $quote->total_discount);

        $this->applier->withoutApplying(function () use ($cart, $lines, $storeId) {
            foreach ($lines as $line) {
                $this->addLine($cart, $line, $storeId);
            }
        });

        $this->setAddresses($cart, $quote, $customer);

        $shippingAddress = $cart->getShippingAddress();
        $shippingAddress->setCollectShippingRates(true);
        $shippingAddress->collectShippingRates();
        $shippingAddress->setShippingMethod($this->shippingMethod($quote, $shippingAddress));

        $payment = $this->paymentMethod($quote);
        $reference = trim((string) $quote->customer_reference) !== '' ? trim((string) $quote->customer_reference) : (string) $quote->quote_number;
        // The cart is not saved yet (check() never saves it), and getPayment() binds the quote only to a
        // saved one.
        $cart->getPayment()->setQuote($cart)->importData(['method' => $payment, 'po_number' => $reference]);

        $cart->setTotalsCollectedFlag(false);
        $cart->collectTotals();

        if (!$shippingAddress->getShippingRateByCode($shippingAddress->getShippingMethod())) {
            throw new KenedoValidationException(KText::_('COMMERCE2_HOST_ORDER_NO_SHIPPING', 'The order cannot be placed in the shop: its shipping method does not deliver to this address. The customer can order it in the shop, or ask the store.'));
        }

        $this->checkTotals($cart, $quote, $lines);

        // What submit() checks first (addresses, shipping and payment method), now - so check() refuses
        // what placing would, while the agent is still there to hear it.
        $this->quoteValidator->validateBeforeSubmit($cart);

        return $cart;
    }

    /**
     * One quote line into the cart: its mapped Magento product, the configuration as the quote froze it,
     * its unit net as the price.
     *
     * @param Quote  $cart
     * @param object $line
     * @param int    $storeId
     *
     * @throws KenedoValidationException
     */
    protected function addLine(Quote $cart, $line, $storeId)
    {
        $snapshot = json_decode((string) $line->product_snapshot, true) ?: [];
        $title = isset($snapshot['title']) ? (string) $snapshot['title'] : ('#' . $line->product_id);

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToFilter('configbox_product_id', (int) $line->product_id);
        $collection->addAttributeToFilter('status', 1);
        $collection->addStoreFilter($storeId);
        $collection->setPageSize(1);
        $mageProductId = (int) $collection->getFirstItem()->getId();

        if (!$mageProductId) {
            throw new KenedoValidationException(sprintf(KText::_('COMMERCE2_HOST_ORDER_UNMAPPED', 'The order cannot be placed in the shop: %s is not sold in the shop. Ask the store.'), $title));
        }

        // A copy: the repository hands out one object per request, and the cart hangs the configured option
        // on it - its final price would then be the product plus the whole configured price for everybody
        // who asks later in the request (the quote priced right after a preview()).
        $product = clone $this->productRepository->getById($mageProductId, false, $storeId, true);

        $optionId = 0;
        foreach ((array) $product->getOptions() as $option) {
            if ($option->getType() === ConfigurationApplier::OPTION_TYPE) {
                $optionId = (int) $option->getId();
                break;
            }
        }

        if (!$optionId) {
            throw new KenedoValidationException(sprintf(KText::_('COMMERCE2_HOST_ORDER_UNMAPPED', 'The order cannot be placed in the shop: %s is not sold in the shop. Ask the store.'), $title));
        }

        $quantity = max(1, (int) $line->quantity);
        $unitNet = round((float) $line->line_total_net / $quantity, 4);

        $product->setSkipCheckRequiredOption(true);

        $request = new DataObject([
            'qty' => $quantity,
            'options' => [$optionId => json_encode($this->configInfo($line, $mageProductId, $unitNet))],
        ]);

        $item = $cart->addProduct($product, $request);

        if (is_string($item)) {
            throw new KenedoValidationException(sprintf(KText::_('COMMERCE2_HOST_ORDER_LINE', 'The order cannot be placed in the shop: %s - %s'), $title, $item));
        }

        $item->setCustomPrice($unitNet);
        $item->setOriginalCustomPrice($unitNet);
        $item->getProduct()->setIsSuperMode(true);

        // The quoted price is final: no cart price rule of the shop on top.
        $item->setNoDiscount(true);
    }

    /**
     * The ConfigBox option value of a frozen line, in the shape ConfigurationApplier gives a live one.
     *
     * @param object $line
     * @param int    $mageProductId
     * @param float  $unitNet
     *
     * @return array
     */
    protected function configInfo($line, $mageProductId, $unitNet)
    {
        $db = KenedoPlatform::getDb();
        $db->setQuery("SELECT * FROM `#__cbx_quote_line_config` WHERE `line_id` = " . (int) $line->id . " ORDER BY `ordering`, `id`");
        $rows = $db->loadObjectList() ?: [];

        $texts = [];
        $selections = [];
        $skus = [];

        foreach ($rows as $row) {
            $question = json_decode((string) $row->question_snapshot, true) ?: [];
            $questionId = (int) $row->question_id;
            $answers = \ConfigboxQuestion::questionExists($questionId) ? \ConfigboxQuestion::getQuestion($questionId)->answers : [];
            // Documents made before the component checked it can hold a number the customer typed as if it were an
            // answer ("12.5" as answer 12). Only an answer of that very question counts, else the typed value does.
            $answer = $row->answer_id ? ($answers[(int) $row->answer_id] ?? null) : null;
            $selections[$questionId] = $answer ? (int) $row->answer_id : (string) ($row->value ?? $row->answer_id);

            if (!empty($row->show_in_overviews)) {
                $texts[] = (isset($question['question_title']) ? $question['question_title'] . ': ' : '') . (string) $row->output_value;
            }

            if ($answer && !empty($answer->sku)) {
                $skus[] = $answer->sku;
            }
        }

        return [
            'cbx_quote_line_id' => (int) $line->id,
            'mage_prod_id' => (int) $mageProductId,
            'prod_id' => (int) $line->product_id,
            'selections' => $selections,
            'totalNet' => $unitNet,
            'totalGross' => round($unitNet * (1 + (float) $line->tax_rate / 100), 4),
            'skus' => $skus,
            'formattedOptionValue' => implode(', ', $texts),
        ];
    }

    /**
     * Billing and shipping address: the quote's snapshots, else the customer's default addresses.
     *
     * @param Quote             $cart
     * @param object            $quote
     * @param CustomerInterface $customer
     *
     * @throws KenedoValidationException
     */
    protected function setAddresses(Quote $cart, $quote, CustomerInterface $customer)
    {
        $defaults = ['billing' => null, 'shipping' => null];
        foreach ((array) $customer->getAddresses() as $address) {
            if ($address->isDefaultBilling()) {
                $defaults['billing'] = $address;
            }
            if ($address->isDefaultShipping()) {
                $defaults['shipping'] = $address;
            }
        }

        foreach (['billing' => $cart->getBillingAddress(), 'shipping' => $cart->getShippingAddress()] as $kind => $target) {

            $snapshot = json_decode((string) $quote->{$kind . '_address_snapshot'}, true);
            $fallback = $defaults[$kind] ?: $defaults['billing'] ?: $defaults['shipping'];

            if ($fallback) {
                $target->importCustomerAddressData($fallback);
            }

            if (is_array($snapshot) && !empty($snapshot['line1'])) {
                $target->setCustomerAddressId(null);
                $this->mirrorSync->applySnapshot($target, $snapshot, $customer->getFirstname(), $customer->getLastname());
                if (!$target->getTelephone()) {
                    $target->setTelephone($this->partyPhone($quote));
                }
            } elseif (!$fallback) {
                throw new KenedoValidationException(KText::_('COMMERCE2_HOST_ORDER_NO_ADDRESS', 'The order cannot be placed in the shop: the quote has no address and the customer\'s account has none either.'));
            }

            $target->setEmail($customer->getEmail());

            // The order's address, not the customer's: with no customer id on it, submit() would save it
            // into their address book and make it their default.
            $target->setCustomerId((int) $customer->getId());
            $target->setSaveInAddressBook(0);
        }
    }

    /**
     * The order must cost what the quote says: items net and item tax, to the cent (one cent of slack per
     * line for rounding). Magento's shipping comes on top and is not compared.
     *
     * @param Quote    $cart
     * @param object   $quote
     * @param object[] $lines
     *
     * @throws KenedoValidationException
     */
    protected function checkTotals(Quote $cart, $quote, array $lines)
    {
        $net = 0.0;
        $tax = 0.0;

        foreach ($cart->getAllVisibleItems() as $item) {
            // Less the discount. Where the shop's prices are entered with tax the discount is with tax, too,
            // and the tax in it is given back as the compensation.
            $net += (float) $item->getRowTotal() - (float) $item->getDiscountAmount() + (float) $item->getDiscountTaxCompensationAmount();
            $tax += (float) $item->getTaxAmount();
        }

        // Against the quote's own total, not the lines the cart was built from: what the customer was
        // quoted is the header.
        $quoteNet = (float) $quote->total_net;

        $slack = 0.01 * (count($lines) + 1);

        if (abs($net - $quoteNet) > $slack || abs($tax - (float) $quote->total_tax) > $slack) {
            throw new KenedoValidationException(sprintf(
                KText::_('COMMERCE2_HOST_ORDER_TOTALS', 'The order cannot be placed in the shop: the shop would charge %1$s net and %2$s tax for it, the quote says %3$s net and %4$s tax. Ask the store to look at the quote.'),
                number_format($net, 2, '.', ''),
                number_format($tax, 2, '.', ''),
                number_format($quoteNet, 2, '.', ''),
                number_format((float) $quote->total_tax, 2, '.', '')
            ));
        }
    }

    // =============================================================================================
    // Small things
    // =============================================================================================

    /**
     * A phone number for an address that has none: the quote's customer's, else its author's, else the one
     * on an address of theirs: the order's other address, the default one, the latest; else their company's
     * (a PunchOut or agent order is often placed by a system account of a company that has a number). The
     * shop's address form asks for one, and a carrier needs it.
     *
     * @param object $quote
     *
     * @return string
     */
    protected function partyPhone($quote)
    {
        $db = KenedoPlatform::getDb();
        $db->setQuery("SELECT `phone` FROM `#__cbx_party` WHERE `id` IN (" . (int) $quote->customer_party_id . ", " . (int) $quote->author_party_id . ") AND `phone` <> '' ORDER BY `id` = " . (int) $quote->customer_party_id . " DESC LIMIT 1");
        $phone = \ConfigboxPhoneHelper::getPlainNumber($db->loadResult());

        if ($phone !== '') {
            return $phone;
        }

        // A preview of a quote not stored yet has no addresses
        $shippingAddressId = isset($quote->shipping_address_id) ? (int) $quote->shipping_address_id : 0;
        $billingAddressId = isset($quote->billing_address_id) ? (int) $quote->billing_address_id : 0;

        $db->setQuery("SELECT a.`phone` FROM `#__cbx_address` AS a JOIN `#__cbx_party` AS p ON p.`id` = a.`party_id`"
            . " WHERE a.`party_id` IN (" . (int) $quote->customer_party_id . ", " . (int) $quote->author_party_id . ") AND a.`phone` <> ''"
            . " ORDER BY a.`party_id` = " . (int) $quote->customer_party_id . " DESC, a.`id` IN (" . $shippingAddressId . ", " . $billingAddressId . ") DESC, a.`id` = p.`default_shipping_address_id` DESC, a.`id` DESC LIMIT 1");
        $phone = \ConfigboxPhoneHelper::getPlainNumber($db->loadResult());

        if ($phone !== '') {
            return $phone;
        }

        foreach ([(int) $quote->customer_party_id, (int) $quote->author_party_id] as $partyId) {
            $company = \ConfigboxCommerce2Company::getCompanyForParty($partyId);
            if (!$company) {
                // The party may be the company itself
                $db->setQuery("SELECT * FROM `#__cbx_company` WHERE `party_id` = " . $partyId . " LIMIT 1");
                $company = $db->loadObject();
            }
            if (!$company) {
                continue;
            }
            $phone = \ConfigboxPhoneHelper::getPlainNumber((string) $company->company_phone);
            if ($phone === '') {
                $db->setQuery("SELECT `phone` FROM `#__cbx_party` WHERE `id` = " . (int) $company->party_id);
                $phone = \ConfigboxPhoneHelper::getPlainNumber($db->loadResult());
            }
            if ($phone !== '') {
                return $phone;
            }
        }

        return '';
    }

    /**
     * The payment method code of a placed Magento order (checkmo, banktransfer, ...), '' when there is none yet.
     *
     * @param string $incrementId
     *
     * @return string
     */
    protected function paymentMethodOf($incrementId)
    {
        try {
            $order = $this->findMagentoOrder((string) $incrementId);
            $payment = $order ? $order->getPayment() : null;

            return $payment ? (string) $payment->getMethod() : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * @param string $incrementId
     *
     * @return \Magento\Sales\Model\Order|null
     */
    protected function findMagentoOrder($incrementId)
    {
        if ($incrementId === '') {
            return null;
        }

        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('increment_id', $incrementId);
        $collection->setPageSize(1);
        $order = $collection->getFirstItem();

        return $order->getId() ? $order : null;
    }

    /**
     * @param object $quote
     *
     * @return string punchout | agent - whose settings count
     */
    protected function origin($quote)
    {
        return \ConfigboxPunchoutOrderHelper::placesHostOrderFor($quote) ? 'punchout' : 'agent';
    }

    /**
     * @param object $quote
     *
     * @return string
     */
    protected function paymentMethod($quote)
    {
        return (string) ConfigboxCommerce2Settings::get($this->origin($quote) . '_host_payment_method', '');
    }

    /**
     * @param object                               $quote
     * @param \Magento\Quote\Model\Quote\Address $address With its rates collected
     *
     * @return string
     */
    protected function shippingMethod($quote, $address)
    {
        return (string) ConfigboxCommerce2Settings::get($this->origin($quote) . '_host_shipping_method', '');
    }

    /**
     * @param int $quoteId
     *
     * @return string Where the order comes from, for its history in the admin
     */
    protected function comment($quoteId)
    {
        $db = KenedoPlatform::getDb();
        $db->setQuery("SELECT * FROM `#__cbx_quote` WHERE `id` = " . (int) $quoteId);
        $quote = $db->loadObject();

        return sprintf(
            $this->origin($quote) === 'punchout'
                ? 'Purchase order %4$s from a purchasing system (PunchOut), ConfigBox quote %1$s, for %2$s (%3$s).'
                : 'Placed by an AI agent from ConfigBox quote %1$s, for %2$s (%3$s).',
            (string) $quote->quote_number,
            $this->lastAccount['email'] ?? '',
            $this->lastAccount['chosenAs'] ?? '',
            (string) $quote->customer_reference
        );
    }

    /**
     * What Magento said, as a refusal the agent can pass on.
     *
     * @param Throwable $e
     *
     * @return KenedoValidationException
     */
    protected function refusal(Throwable $e)
    {
        if ($e instanceof KenedoValidationException) {
            return $e;
        }

        \KLog::log('Agent host order failed: ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString(), 'error');

        // Magento's own refusals (a required address field, stock) are written for people; anything
        // else is a fault, logged above and not handed to the agent.
        if ($e instanceof \Magento\Framework\Exception\LocalizedException) {
            return new KenedoValidationException(sprintf(KText::_('COMMERCE2_HOST_ORDER_FAILED', 'The order cannot be placed in the shop: %s'), $e->getMessage()));
        }

        return new ConfigboxHostOrderUnavailable(KText::_('COMMERCE2_HOST_ORDER_FAULT', 'The order cannot be placed in the shop right now. The store has been told; the customer can order the quote in the shop.'));
    }
}
