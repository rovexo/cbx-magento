<?php

namespace Rovexo\Cbx\Model\BuyRequest;

use ConfigboxConfiguration;
use ConfigboxQuestion;
use ConfigboxUserHelper;
use Exception;
use KenedoModel;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Rovexo\Cbx\Model\BuyingOptions;
use Rovexo\Cbx\Model\Prepare;

/**
 * Puts the customer's ConfigBox configuration into a Magento buy request.
 *
 * The storefront submits a placeholder value for the `configbox` option (see the option's
 * template) — the real value is assembled here, from the ConfigBox cart position the
 * configurator was bound to, and written into the request just before Magento turns it into a
 * quote or wishlist item.
 *
 * This used to exist twice, near-identically, in Plugin\Quote and Plugin\Wishlist. Both now
 * delegate here, so the two paths cannot drift apart.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ConfigurationApplier
{
    /**
     * Magento option type this applies to
     */
    const OPTION_TYPE = 'configbox';

    /**
     * @var Prepare
     */
    protected $_prepare;

    /**
     * ConfigurationApplier constructor.
     *
     * @param Prepare $prepare Prepare object
     */
    /**
     * @var int How many withoutApplying() calls are running (they may nest)
     */
    protected $_suspended = 0;

    /**
     * @var BuyingOptions
     */
    protected $_buyingOptions;

    /** @var RefusalNote */
    protected $_refusalNote;

    public function __construct(Prepare $prepare, BuyingOptions $buyingOptions, ?RefusalNote $refusalNote = null)
    {
        $this->_prepare = $prepare;
        $this->_buyingOptions = $buyingOptions;
        $this->_refusalNote = $refusalNote
            ?? \Magento\Framework\App\ObjectManager::getInstance()->get(RefusalNote::class);
    }

    /**
     * ConfigBox says no to this product in the cart: the exception the cart controller turns into its message, and
     * the same text noted for the controller's answer (Plugin\Checkout\CartAddRefusalCookie), so that the customer
     * gets the reason even where Magento's session would lose it.
     *
     * @param \Magento\Framework\Phrase $reason
     * @param \Throwable|null $previous
     *
     * @return LocalizedException
     */
    protected function refusal(\Magento\Framework\Phrase $reason, ?\Throwable $previous = null): LocalizedException
    {
        $refusal = new LocalizedException($reason, $previous instanceof \Exception ? $previous : null);
        $this->_refusalNote->note((string) $refusal->getMessage());

        return $refusal;
    }

    /**
     * Run $callback with apply() switched off: for code that puts a configuration it already has into
     * the cart (an order made from a frozen ConfigBox quote, AgentOrderPlacer). apply() would replace it
     * with whatever the visitor's ConfigBox session holds, priced from today's product.
     *
     * A switch on this shared instance and never a request key: a buy request is stored with the item
     * and replayed on reorder, so a key in it would switch apply() off there too.
     *
     * @param callable $callback
     *
     * @return mixed What $callback returns
     */
    public function withoutApplying(callable $callback)
    {
        $this->_suspended++;

        try {
            return $callback();
        } finally {
            $this->_suspended--;
        }
    }

    /**
     * Write the current ConfigBox configuration into the buy request, for every ConfigBox
     * option the product carries.
     *
     * Refused (LocalizedException) for somebody who may not order the product: ConfigBox's buying options
     * (Model\BuyingOptions) - a customer group without checkout, prices that come with a quote. This is the one
     * way a ConfigBox product gets into Magento's cart, so the refusal holds for the product page, REST, GraphQL,
     * the wish list and a reorder alike. The buttons on the product page are a courtesy on top.
     *
     * @param Product    $product    Product being added
     * @param DataObject $request    Buy request, modified in place
     * @param int|null   $customerId The cart's Magento customer (0: not signed in); null for the session's
     * @param bool       $intoCart   false for the wish list: keeping a configuration is no order, so nothing is
     *                               refused there - moving it to the cart later comes through here again
     * @param Quote|null $quote      The cart the product goes into, where known: a line of this cart that Magento
     *                               adds again keeps its own position (see _resolvePositionId())
     *
     * @throws Exception
     *
     * @return void
     */
    public function apply(Product $product, DataObject $request, ?int $customerId = null, bool $intoCart = true, ?Quote $quote = null)
    {
        if ($this->_suspended > 0) {
            return;
        }

        $options = $product->getOptions();

        if (!$options) {
            return;
        }

        foreach ($options as $option) {
            if ($option->getType() !== self::OPTION_TYPE) {
                continue;
            }

            // The sign-in gate, at the last way in. A store that configures for signed-in
            // customers only (setting configurator_requires_login) never shows a guest the
            // configurator, but a buy request is a POST anyone can send; this is where it
            // stops. A LocalizedException is what the cart controller turns into a message on
            // the page, instead of the generic "we can't add this item".
            if (\ConfigboxPermissionHelper::canUseConfigurator() == false) {
                throw $this->refusal(__('Please sign in to order a configured product.'));
            }

            $requestData = $request->getData();
            $optionId = $option->getId();
            $submitted = isset($requestData['options'][$optionId]) ? $requestData['options'][$optionId] : null;

            $positionId = $this->_resolvePositionId($product, $submitted, $quote, (int) $optionId);
            $configuration = ConfigboxConfiguration::getInstance($positionId);

            if ($intoCart) {
                $buying = $this->_buyingOptions->forProduct((int) $configuration->getProductId(), $customerId);
                if (!$buying->mayOrder) {
                    throw $this->refusal(__($buying->orderBlocker));
                }
            }

            $configuration->storeSelectionsInDb();

            $requestData['options'][$optionId] = json_encode(
                $this->_buildConfigInfo($product, $positionId, $configuration)
            );

            // A question can be the quantity ordered (drives_cart_quantity): the number entered in the
            // configurator is the cart's quantity, whatever the product page's quantity field says.
            $quantity = $this->getDrivenQuantity((int) $configuration->getProductId(), $positionId);
            if ($quantity !== null) {
                $requestData['qty'] = $quantity;
            }

            $request->setData($requestData);

            // Refused with its reason where ConfigBox says no: a product the product builder has not released (CBX 4.1)
            try {
                KenedoModel::getModel('ConfigboxModelCartposition')->editPosition($positionId, ['finished' => 1]);
            } catch (\KenedoValidationException $e) {
                throw $this->refusal(new \Magento\Framework\Phrase($e->getMessage()), $e);
            }
        }
    }

    /**
     * The option's stored value as ConfigBox has the line's configuration now: prices for the customer signed in, in
     * the base currency, and the text of the answers that are still there. Null where there is nothing to bring up to
     * date (an AI agent's order from a quote carries no position; a position that is gone).
     *
     * The shared position model is set to the line's position for the moment, because ConfigBox prices a position with
     * the configuration of the model's current position, and is put back afterwards.
     *
     * @param Product $product    The line's product
     * @param array   $configInfo The option's stored value
     *
     * @return array|null
     */
    public function refreshConfigInfo(Product $product, array $configInfo)
    {
        $positionId = (int) ($configInfo['position_id'] ?? 0);

        if ($positionId === 0) {
            return null;
        }

        $positionModel = KenedoModel::getModel('ConfigboxModelCartposition');
        $previousId = $positionModel->getId();

        try {
            if (!$positionModel->setId($positionId, false) || !$positionModel->getPosition($positionId)) {
                return null;
            }
            return $this->_buildConfigInfo($product, $positionId, ConfigboxConfiguration::getInstance($positionId));
        } catch (\Throwable $e) {
            \KLog::log('Bringing cart position ' . $positionId . ' of Magento\'s cart up to date failed: ' . $e->getMessage(), 'error');
            return null;
        } finally {
            // Back to the position it had, without setId(): with no id that would look for one and might make it.
            \Closure::bind(function ($id) {
                $this->id = $id;
                $this->forgetMemoizedData();
            }, $positionModel, get_class($positionModel))($previousId);
        }
    }

    /**
     * Find the ConfigBox cart position this add-to-cart is about.
     *
     * Normally that is the position the configurator bound itself to earlier in the session —
     * both a plain add-to-cart and Magento's "Edit" round-trip arrive here with it set, and
     * using it is what makes an edit update the customer's configuration rather than start a
     * new one.
     *
     * When there is NO session position, the request is a REPLAY of a stored buy request:
     * a reorder, an admin reorder, or a wishlist item added in an earlier session. Those carry
     * the customer's configuration in the submitted option value, and it used to be thrown
     * away — a fresh, DEFAULT position was created and its configuration silently substituted
     * for the one the customer actually ordered, at a different price. So replay it onto a new
     * position instead: new, because the original belongs to a completed order and must not be
     * mutated.
     *
     * A line that is ALREADY in the same cart is no replay either, whatever the session is bound to: Magento adds a
     * cart's lines again when it saves the cart with their product options loaded (CartItemPersister ->
     * Quote::updateItem -> addProduct), which happens when a customer signs in while the cart page's own requests
     * are still running. Treated as a replay, the account's line came back as a COPY of its position (journey B08,
     * under load, 2026-12-23).
     *
     * @param Product     $product   Product being added
     * @param string|array|null $submitted Option value carried by the buy request (an array in a reorder's), if any
     * @param Quote|null  $quote     The cart it goes into, where known
     * @param int         $optionId  The product's ConfigBox option
     *
     * @throws Exception
     *
     * @return int ConfigBox cart position id
     */
    protected function _resolvePositionId(Product $product, $submitted, ?Quote $quote = null, int $optionId = 0)
    {
        $positionModel = KenedoModel::getModel('ConfigboxModelCartposition');
        $sessionPositionId = $positionModel->getId();

        $submittedConfig = $this->_decodeSubmitted($submitted);
        $selections = !empty($submittedConfig['selections']) ? $submittedConfig['selections'] : [];
        $submittedPositionId = isset($submittedConfig['position_id']) ? $submittedConfig['position_id'] : null;

        // The configuration of the page the visitor adds from: the product page's field carries its number only
        // (configbox/m2), never selections - a stored value (wishlist, reorder, Edit) goes the way below as before.
        // A visitor with several product pages open has one configuration per page, and the session names only the
        // one used last, so the page's own counts where it is the visitor's (ConfigboxModelCartposition::
        // userOwnsPosition()) and of this product: still open, it goes into the cart itself; already in the cart
        // (finished), a new one is made from it - the page was added once more. Anybody else's number counts as
        // absent.
        if (!$selections && $submittedPositionId && (int) $submittedPositionId !== (int) $sessionPositionId
            && $positionModel->userOwnsPosition((int) $submittedPositionId)) {
            $cbProductId = (int) $this->_prepare->getCbProductId($product->getId());
            // The model is shared and getPosition() gives what it loaded first in the request, whatever number is
            // asked: forgotten before, so that this one is read, and after, so that nobody else gets it
            $positionModel->forgetMemoizedData();
            $submittedPosition = $positionModel->getPosition((int) $submittedPositionId);
            $positionModel->forgetMemoizedData();
            if ($submittedPosition && (int) $submittedPosition->id === (int) $submittedPositionId
                && (int) $submittedPosition->prod_id === $cbProductId) {
                if (empty($submittedPosition->finished)) {
                    return (int) $submittedPositionId;
                }
                return $this->createPositionWith(
                    $this->_ensureCartId(),
                    $cbProductId,
                    ConfigboxConfiguration::getInstance((int) $submittedPositionId)->getSelections(false)
                );
            }
        }

        // A replay is a buy request that carries a real configuration belonging to a DIFFERENT
        // position than the one the configurator is currently bound to. Magento's "Edit"
        // round-trip carries the SAME position — the customer just reconfigured it — so it is
        // not a replay and must keep using the session position.
        $isReplay = $selections && $submittedPositionId != $sessionPositionId;

        if ($isReplay && $submittedPositionId && $this->quoteHasPosition($quote, $optionId, (int) $submittedPositionId)) {
            return (int) $submittedPositionId;
        }

        if (!$isReplay && $sessionPositionId) {
            return $sessionPositionId;
        }

        return $this->createPositionWith(
            $this->_ensureCartId(),
            $this->_prepare->getCbProductId($product->getId()),
            $isReplay ? $selections : []
        );
    }

    /**
     * Whether a line of this cart already carries this ConfigBox position in its option.
     *
     * @param Quote|null $quote      The cart
     * @param int        $optionId   The product's ConfigBox option
     * @param int        $positionId ConfigBox cart position id
     *
     * @return bool
     */
    protected function quoteHasPosition(?Quote $quote, int $optionId, int $positionId)
    {
        if ($quote === null || $optionId === 0 || $positionId === 0) {
            return false;
        }

        foreach ($quote->getAllItems() as $item) {
            if ($item->isDeleted()) {
                continue;
            }
            $option = $item->getOptionByCode('option_' . $optionId);
            if ($option === null) {
                continue;
            }
            $value = json_decode((string) $option->getValue(), true);
            if (is_array($value) && (int) ($value['position_id'] ?? 0) === $positionId) {
                return true;
            }
        }

        return false;
    }

    /**
     * A new position of a ConfigBox cart with these selections; questions that are gone are left out.
     *
     * @param int   $cbCartId    ConfigBox cart id
     * @param int   $cbProductId ConfigBox product id
     * @param array $selections  Question id => selection, as a stored configuration carries them
     *
     * @throws Exception
     *
     * @return int ConfigBox cart position id
     */
    public function createPositionWith($cbCartId, $cbProductId, array $selections)
    {
        $positionId = (int) KenedoModel::getModel('ConfigboxModelCartposition')->createPosition($cbCartId, $cbProductId);

        if ($selections) {
            $configuration = ConfigboxConfiguration::getInstance($positionId);
            foreach ($selections as $questionId => $selection) {
                if (ConfigboxQuestion::questionExists($questionId) == false) {
                    continue;
                }
                $configuration->setSelection($questionId, $selection);
            }
            $configuration->storeSelectionsInDb();
        }

        return $positionId;
    }

    /**
     * The ConfigBox cart to add a position to, creating one — and the user it belongs to — if
     * this session has none yet.
     *
     * `#__cbx_carts.user_id` is a foreign key onto `#__cbx_users`, so a cart cannot
     * be created before a ConfigBox user exists. On the storefront one always does by this
     * point: opening the configurator runs ensureProperCartEnvironment(), which makes a
     * temporary user. A REPLAYED buy request has been through no such page — a customer
     * clicking Reorder in their account goes straight to Magento's add-to-cart — so it used to
     * reach createCart() with the session user still 0 and die on the constraint:
     *
     *     mysqli_sql_exception 1452: Cannot add or update a child row: a foreign key constraint
     *     fails (`configbox_carts`, CONSTRAINT `configbox_carts_ibfk_1` FOREIGN KEY (`user_id`)
     *     REFERENCES `configbox_users` (`id`))
     *
     * The customer saw an empty cart and no error at all. Creating the temporary user first is
     * what every other entry point in the library does before it creates a cart — see
     * ConfigboxModelConfiguratorpage::ensureProperCartEnvironment() and the cart controller.
     *
     * @throws Exception
     *
     * @return int ConfigBox cart id
     */
    protected function _ensureCartId()
    {
        if (!ConfigboxUserHelper::getUserId()) {
            ConfigboxUserHelper::setUserId(ConfigboxUserHelper::createNewUser());
        }

        $cartModel = KenedoModel::getModel('ConfigboxModelCart');
        $cartId = $cartModel->getSessionCartId();

        if (!$cartId) {
            $cartId = $cartModel->createCart();
            // Remember it, or the next add-to-cart in this session creates yet another cart and
            // the one just made is orphaned.
            $cartModel->setSessionCartId($cartId);
        }

        return $cartId;
    }

    /**
     * Decode a submitted option value, if it holds a real stored configuration.
     *
     * The storefront submits the page's configuration number (`{"position_id": n}`, or a placeholder
     * string from a component before 4.1.2). Only a JSON object carrying a `selections` map, a value that
     * came out of a previously stored configuration, is ever replayed.
     *
     * @param string|array|null $submitted Option value carried by the buy request (an array in a reorder's)
     *
     * @return array Decoded configuration, empty when there is nothing to replay
     */
    protected function _decodeSubmitted($submitted)
    {
        // A reorder's buy request holds the order's option value already unserialized (Magento's
        // OrderInfoBuyRequestGetter puts the order item's option_value in place of the string)
        if (is_array($submitted)) {
            $decoded = $submitted;
        } elseif (!is_string($submitted) || $submitted === '') {
            return [];
        } else {
            $decoded = json_decode($submitted, true);
        }

        // The page's own configuration, by its number only (configbox/m2 writes {"position_id": n} into the field):
        // nothing to replay, see _resolvePositionId() for whose it may be
        if (is_array($decoded) && empty($decoded['selections']) && !empty($decoded['position_id']) && is_numeric($decoded['position_id'])) {
            return ['position_id' => (int) $decoded['position_id'], 'selections' => []];
        }

        if (!is_array($decoded) || empty($decoded['selections']) || !is_array($decoded['selections'])) {
            return [];
        }

        return $decoded;
    }

    /**
     * The quantity a question of this configuration states, or null when the cart's own quantity counts.
     *
     * @param int $cbProductId ConfigBox product id
     * @param int $positionId  ConfigBox cart position id
     *
     * @return int|null
     */
    public function getDrivenQuantity($cbProductId, $positionId)
    {
        // Whether the question applies is asked of the position the component is on.
        \ConfigboxConfiguratorApiHelper::bindPosition($positionId);
        $question = ConfigboxQuestion::getCartQuantityQuestion($cbProductId);

        if (!$question) {
            return null;
        }

        return $question->getCartQuantity(ConfigboxConfiguration::getInstance($positionId)->getSelection($question->id));
    }

    /**
     * The quantity of a cart line was changed in Magento's cart: where a question is the quantity, the
     * change goes through that question, so rules and prices follow (a price table by quantity), as in
     * ConfigBox's own cart (controllers/cart.php, storeQuantity).
     *
     * @param Product $product    The line's product
     * @param string  $optionJson The line's stored option value
     * @param int     $quantity   The new quantity
     *
     * @return string|null The new option value, null when the line stays as it is
     *
     * @throws LocalizedException when the configuration does not take this quantity
     */
    public function applyCartQuantity(Product $product, $optionJson, $quantity)
    {
        $info = $this->_decodeSubmitted($optionJson);

        // A line of a frozen ConfigBox quote (AgentOrderPlacer) has no position and keeps its price.
        if ($this->_suspended > 0 || empty($info['position_id']) || empty($info['prod_id'])) {
            return null;
        }

        $positionId = (int) $info['position_id'];
        $positionModel = KenedoModel::getModel('ConfigboxModelCartposition');
        $previousId = (int) $positionModel->getId();

        try {
            if (!\ConfigboxConfiguratorApiHelper::bindPosition($positionId)) {
                return null;
            }

            $question = ConfigboxQuestion::getCartQuantityQuestion((int) $info['prod_id']);

            if (!$question) {
                return null;
            }

            // What the LINE holds decides, not the position: Magento sets the unchanged quantity again
            // while it handles a cart, also while "Edit" has just entered another one in the position.
            $stored = isset($info['selections'][$question->id]) ? $info['selections'][$question->id] : null;

            if ($question->getCartQuantity($stored) === $quantity) {
                return null;
            }

            // Answers of an "Edit" that was never saved are not part of the line.
            $configuration = ConfigboxConfiguration::getInstance($positionId);
            foreach ($info['selections'] as $questionId => $selection) {
                if (ConfigboxQuestion::questionExists($questionId) && (string) $configuration->getSelection($questionId) !== (string) $selection) {
                    $configuration->setSelection($questionId, $selection);
                }
            }

            $current = $configuration->getSelection($question->id);

            $selection = $question->applyCartQuantity($current, $quantity);

            if ($question->getCartQuantity($question->getStorableValue($selection)) !== $quantity) {
                throw new LocalizedException(__(\KText::_('The quantity of this item is set in its configuration. Please edit the item to change it.')));
            }

            $validity = $question->isValidValue($selection);

            if ($validity !== true) {
                throw new LocalizedException(new \Magento\Framework\Phrase((string) $validity));
            }

            $answer = \ConfigboxConfiguratorHelper::getMakeSelectionResponse($question->id, $selection, 0, true);

            if (!empty($answer['error'])) {
                throw new LocalizedException(new \Magento\Framework\Phrase((string) $answer['error']));
            }

            $configuration->storeSelectionsInDb();

            return json_encode($this->_buildConfigInfo($product, $positionId, $configuration));
        } finally {
            if ($previousId) {
                $positionModel->setId($previousId, false);
            }
        }
    }

    /**
     * Assemble the value Magento stores for the option — the text a cart line prints, the SKUs
     * and the totals it prices from.
     *
     * @param Product               $product       Product being added
     * @param int                   $positionId    ConfigBox cart position id
     * @param ConfigboxConfiguration $configuration Configuration on that position
     *
     * @throws Exception
     *
     * @return array
     */
    protected function _buildConfigInfo(Product $product, $positionId, ConfigboxConfiguration $configuration)
    {
        // The line's own Magento product decides the tax of its prices, not the product page seen last: a store may sell one
        // ConfigBox product as two Magento products (Model\Pricing\HostProductNote)
        (new \Rovexo\Cbx\Model\Pricing\HostProductNote())->note((int) $configuration->getProductId(), (int) $product->getId());

        $positionModel = KenedoModel::getModel('ConfigboxModelCartposition');
        $positionModel->setId($positionId, false);
        $positionDetails = $positionModel->getPositionDetails();

        // The component's totals are those of the whole line, the position's quantity included. Magento
        // multiplies the option's price with the line's quantity itself, so it gets the price of one.
        $quantity = max(1, (int) $positionDetails->quantity);

        $skus = [];
        $texts = [];

        foreach ($configuration->getSelections() as $questionId => $selection) {
            if (ConfigboxQuestion::questionExists($questionId) == false) {
                continue;
            }

            $question = ConfigboxQuestion::getQuestion($questionId);

            // A question having answers does NOT mean its selection is an answer id: a
            // question type may store something else entirely and still own answers. The
            // accessory type does exactly that — its selection is a JSON map of answer id to
            // chosen quantity — so the raw selection string landed here as an array key and
            // raised "Undefined array key", which Magento's error handler promotes to an
            // exception. The customer just saw "We can't add this item to your shopping cart
            // right now" and the add was lost.
            //
            // Only dimensions/stabilizer-style types escaped it, because they carry no answers
            // at all and skip this branch.
            //
            // INTERIM: this guard just stops the fatal, so such a type contributes no SKU.
            // The real answer is a per-type getSku() on the question, which can return the
            // SKUs of every chosen accessory rather than assuming a single answer.
            if (!empty($question->answers) && isset($question->answers[$selection]) && $question->answers[$selection]->sku) {
                $skus[] = $question->answers[$selection]->sku;
            }

            $texts[] = $question->title . ': ' . $question->getOutputValue($selection);
        }

        // The selections travel in the quote option JSON into cart, order and every later replay,
        // so they are stored in their PUBLIC form: an upload record keeps its stored file name
        // but never the server path or data-folder URL (the component resolves the file from the
        // name inside the upload folder alone). An old record that still carries a path is
        // cleaned here the next time it passes through.
        $selections = [];
        foreach ($configuration->getSelections() as $questionId => $selection) {
            $selections[$questionId] = ConfigboxQuestion::getPublicSelectionOf($questionId, $selection);
        }

        $configInfo = [
            'position_id' => $positionId,
            'mage_prod_id' => $product->getId(),
            'prod_id' => $configuration->getProductId(),
            'selections' => $selections,
            'totalNet' => $positionDetails->totalUnreducedNet / $quantity,
            'totalGross' => $positionDetails->totalUnreducedGross / $quantity,
            // In the base currency, which is what Magento prices a line in (CbConfigurator::getOptionPrice()).
            'baseTotalNet' => $positionDetails->baseTotalUnreducedNet / $quantity,
            'baseTotalGross' => $positionDetails->baseTotalUnreducedGross / $quantity,
            'skus' => $skus,
            'formattedOptionValue' => implode(', ', $texts),
        ];

        // Customization hook: a store can append METADATA to the stored option JSON. Define the
        // global function in a customization system_overrides/ file (those load at ConfigBox
        // boot, which has necessarily happened by the time this runs); whatever associative
        // array it returns is stored under the 'metadata' key and travels with the quote item
        // into cart and order. Core readers pick their keys by name, so the extra key is inert
        // to them — it exists for other modules to consume downstream. Same hook style as
        // overrideGetFormattedOptionValue() (see CbConfigurator::getFormattedOptionValue).
        if (function_exists('appendConfigInfoMetadata')) {
            $metadata = appendConfigInfoMetadata($configInfo, $positionId);
            if (is_array($metadata) && count($metadata)) {
                $configInfo['metadata'] = $metadata;
            }
        }

        return $configInfo;
    }
}
