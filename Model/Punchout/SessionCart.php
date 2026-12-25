<?php

namespace Rovexo\Cbx\Model\Punchout;

use KenedoModel;
use KenedoValidationException;
use KSession;
use KText;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\DataObject;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\StoreManagerInterface;
use Rovexo\Cbx\Model\BuyRequest\ConfigurationApplier;
use Rovexo\Cbx\Model\Quote\GroupDiscount;

/**
 * The Magento cart of a PunchOut session (ConfigboxPunchoutHelper): somebody came from a purchasing
 * system, fills Magento's cart, and the cart goes back there as a requisition.
 *
 * - start(): the session gets a cart of its own. The account is shared by the buying organisation, and
 *   signing in gives the browser the account's one active cart - whatever a colleague has in it right now.
 *   So a fresh cart is pinned to THIS browser's checkout session (which keeps to its own quote id);
 *   colleagues' carts stay theirs.
 * - toConfigboxCart(): what the buyer sees in Magento's cart, as a ConfigBox cart to be frozen and
 *   serialized. Built new from the cart's items - configuration and quantity as the item carries them -
 *   because an item and the configurator's position can have drifted apart (changed and not added again,
 *   or one position behind two items).
 * - fill(): the other way, for a reopened requisition (edit, inspect).
 * - close(): the requisition went back; the cart is done.
 */
class SessionCart
{
    /** @var CheckoutSession */
    private $checkoutSession;
    /** @var CustomerSession */
    private $customerSession;
    /** @var CustomerRepositoryInterface */
    private $customerRepository;
    /** @var QuoteFactory */
    private $quoteFactory;
    /** @var CartRepositoryInterface */
    private $cartRepository;
    /** @var StoreManagerInterface */
    private $storeManager;
    /** @var ProductRepositoryInterface */
    private $productRepository;
    /** @var ProductCollectionFactory */
    private $productCollectionFactory;
    /** @var ConfigurationApplier */
    private $applier;
    /** @var CartRegistry */
    private $registry;

    public function __construct(
        CheckoutSession $checkoutSession,
        CustomerSession $customerSession,
        CustomerRepositoryInterface $customerRepository,
        QuoteFactory $quoteFactory,
        CartRepositoryInterface $cartRepository,
        StoreManagerInterface $storeManager,
        ProductRepositoryInterface $productRepository,
        ProductCollectionFactory $productCollectionFactory,
        ConfigurationApplier $applier,
        CartRegistry $registry
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->customerSession = $customerSession;
        $this->customerRepository = $customerRepository;
        $this->quoteFactory = $quoteFactory;
        $this->cartRepository = $cartRepository;
        $this->storeManager = $storeManager;
        $this->productRepository = $productRepository;
        $this->productCollectionFactory = $productCollectionFactory;
        $this->applier = $applier;
        $this->registry = $registry;
    }

    /**
     * An empty cart for this browser only. Call it after the account was signed in, and keep the id with the
     * PunchOut session (host_cart_id): CartRegistry tells by it that the cart is not the customer's own.
     *
     * @return int The cart's id
     */
    public function start()
    {
        $quote = $this->quoteFactory->create();
        $quote->setStore($this->storeManager->getStore());
        $quote->assignCustomer($this->customerRepository->getById((int) $this->customerSession->getCustomerId()));
        $quote->setIsActive(true);
        $this->cartRepository->save($quote);

        $this->checkoutSession->replaceQuote($quote);
        $this->registry->setCurrent((int) $quote->getId());

        return (int) $quote->getId();
    }

    /**
     * Puts the positions of a ConfigBox cart into this browser's Magento cart, through the same way a
     * customer's "Add to cart" goes.
     *
     * @param int $cbCartId
     *
     * @return void
     *
     * @throws KenedoValidationException when a product is not sold in this store view
     */
    public function fill($cbCartId)
    {
        $details = KenedoModel::getModel('ConfigboxModelCart')->getCartDetails((int) $cbCartId);
        $quote = $this->checkoutSession->getQuote();
        $positionModel = KenedoModel::getModel('ConfigboxModelCartposition');

        foreach ($details && !empty($details->positions) ? $details->positions : [] as $position) {
            list($product, $optionId) = $this->findProduct((int) $position->prod_id, (string) $position->productTitle);

            // The applier takes the configuration from the position this session is on.
            $positionModel->setId((int) $position->id);

            $added = $quote->addProduct($product, new DataObject([
                'qty' => max(1, (int) $position->quantity),
                'options' => [$optionId => '1'],
            ]));

            if (is_string($added)) {
                throw new KenedoValidationException($added);
            }
        }

        // The next configurator this visitor opens starts a position of its own.
        KSession::set('cart_position_id', 0, 'com_configbox');

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        $this->cartRepository->save($quote);
        $this->checkoutSession->replaceQuote($quote);
    }

    /**
     * This browser's Magento cart as a new ConfigBox cart, in the order of its lines.
     *
     * THE PRICES ARE MAGENTO'S. ConfigBox knows only what the configuration adds; the product's own price,
     * group, tier and special prices and cart rules are Magento's. So every line comes with the net Magento
     * charges for it and, apart from that, the ConfigBox customer group's discount on it (GroupDiscount):
     * the requisition has to be frozen at that - it is what the buyer sees in the cart.
     *
     * Refused, naming the line, when it holds something the requisition could not carry: a product without
     * a ConfigBox configuration, or further Magento options on the product.
     *
     * @return array{cartId: int, lines: array<int,array>} The ConfigBox cart and, per position id, what
     *                                                      ConfigboxPrices::setHostLines() takes; cartId 0
     *                                                      when Magento's cart is empty
     *
     * @throws KenedoValidationException
     */
    public function toConfigboxCart()
    {
        $quote = $this->checkoutSession->getQuote();
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();

        /** @var Item[] $items */
        $items = array_values($quote->getAllVisibleItems());

        if (!$items) {
            return ['cartId' => 0, 'lines' => []];
        }

        $configurations = [];
        foreach ($items as $item) {
            $configurations[] = $this->readConfiguration($item);
        }

        $cartModel = KenedoModel::getModel('ConfigboxModelCart');
        $positionModel = KenedoModel::getModel('ConfigboxModelCartposition');
        $cbCartId = (int) $cartModel->createCart();

        $lines = [];

        foreach ($items as $index => $item) {
            $configuration = $configurations[$index];
            $positionId = $this->applier->createPositionWith($cbCartId, (int) $configuration['prod_id'], (array) $configuration['selections']);
            $positionModel->editPosition($positionId, ['quantity' => (int) $item->getQty(), 'finished' => 1]);
            $this->keepConfigurationCode($positionId, $configuration, (int) $item->getQty());

            // What Magento charges, without tax (a discount on prices entered with tax has tax in it) - and
            // without the group's discount, which goes along on its own.
            $charged = (float) $item->getBaseRowTotal() - (float) $item->getBaseDiscountAmount() + (float) $item->getBaseDiscountTaxCompensationAmount();
            $groupDiscount = (float) $item->getData(GroupDiscount::ITEM_DISCOUNT);

            $lines[$positionId] = ['net' => round($charged + $groupDiscount, 4), 'discount' => $groupDiscount];
        }

        $cartModel->forgetMemoizedData();
        $cartModel->setSessionCartId($cbCartId);

        return ['cartId' => $cbCartId, 'lines' => $lines];
    }

    /**
     * The cart went back to the purchasing system: nobody finds it again. Call it before signing out.
     *
     * @return void
     */
    public function close()
    {
        $quote = $this->checkoutSession->getQuote();

        if ($quote->getId()) {
            $quote->setIsActive(false);
            $this->cartRepository->save($quote);
        }

        $this->checkoutSession->clearQuote();
        $this->registry->setCurrent(0);
    }

    /**
     * The copy takes over the configuration code of the position the line was made from (a PunchOut line reopened from
     * an order message keeps its code there): the same configuration keeps its code, and a register gives out no second
     * number. ConfigBox decides whether the code still fits (ConfigboxConfigurationCodes::takeOverFromLine(), component
     * 4.1.0); older components have no codes and nothing happens.
     *
     * @param int   $positionId    The new ConfigBox position
     * @param array $configuration The line's ConfigBox option value
     * @param int   $quantity      The line's quantity
     *
     * @return void
     */
    protected function keepConfigurationCode($positionId, array $configuration, $quantity)
    {
        $sourceId = (int) ($configuration['position_id'] ?? 0);

        if ($sourceId === 0 || !is_callable(['ConfigboxConfigurationCodes', 'takeOverFromLine'])) {
            return;
        }

        $db = \KenedoPlatform::getDb();
        $db->setPreparedQuery("SELECT `configuration_code` FROM `#__configbox_cart_positions` WHERE `id` = :id", ['id' => $sourceId]);
        $code = (string) $db->loadResult();

        if ($code === '') {
            return;
        }

        $line = (object) [
            'product_id' => (int) $configuration['prod_id'],
            'quantity' => (int) $quantity,
            'configuration_code' => $code,
        ];
        \ConfigboxConfigurationCodes::takeOverFromLine((int) $positionId, $line, array_map('strval', (array) $configuration['selections']));
    }

    /**
     * The ConfigBox configuration a cart line carries.
     *
     * @param Item $item
     *
     * @return array prod_id, selections and position_id (the position the line points at, 0 for none), as
     *               ConfigurationApplier stored them
     *
     * @throws KenedoValidationException
     */
    private function readConfiguration(Item $item)
    {
        $configuration = null;
        $others = false;
        $optionIds = $item->getOptionByCode('option_ids');

        foreach ($optionIds ? array_filter(explode(',', (string) $optionIds->getValue())) : [] as $optionId) {
            $option = $item->getProduct()->getOptionById($optionId);
            $value = $item->getOptionByCode('option_' . $optionId);

            if ($option && $value && $option->getType() === ConfigurationApplier::OPTION_TYPE) {
                $configuration = json_decode((string) $value->getValue(), true);
            } else {
                $others = true;
            }
        }

        if (!is_array($configuration) || empty($configuration['prod_id']) || $others) {
            throw new KenedoValidationException(sprintf(
                KText::_('PUNCHOUT_HOST_PRODUCT', 'This cart cannot be transferred: "%s" cannot be ordered through a purchasing system. Please remove it from the cart.'),
                (string) $item->getName()
            ));
        }

        return [
            'prod_id' => $configuration['prod_id'],
            'selections' => $configuration['selections'] ?? [],
            // keepConfigurationCode() takes the code over from it
            'position_id' => (int) ($configuration['position_id'] ?? 0),
        ];
    }

    /**
     * The Magento product a ConfigBox product is sold as, and its ConfigBox option.
     *
     * @param int    $cbProductId
     * @param string $title
     *
     * @return array [\Magento\Catalog\Model\Product, int option id]
     *
     * @throws KenedoValidationException
     */
    private function findProduct($cbProductId, $title)
    {
        $storeId = (int) $this->storeManager->getStore()->getId();

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToFilter('configbox_product_id', $cbProductId);
        $collection->addAttributeToFilter('status', 1);
        $collection->addStoreFilter($storeId);
        $collection->setPageSize(1);
        $id = (int) $collection->getFirstItem()->getId();

        if ($id) {
            $product = $this->productRepository->getById($id, false, $storeId, true);
            foreach ((array) $product->getOptions() as $option) {
                if ($option->getType() === ConfigurationApplier::OPTION_TYPE) {
                    return [$product, (int) $option->getId()];
                }
            }
        }

        throw new KenedoValidationException(sprintf(KText::_('COMMERCE2_HOST_ORDER_UNMAPPED', 'The order cannot be placed in the shop: %s is not sold in the shop. Ask the store.'), $title));
    }
}
