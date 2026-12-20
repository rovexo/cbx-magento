<?php
namespace Rovexo\Cbx\Model;

use Magento\Customer\Model\Session as CustomerSession;
use Psr\Log\LoggerInterface;

/**
 * What a customer may do with a ConfigBox product on Magento: put it in Magento's cart (and order it), ask for a
 * quote, or neither. The Magento side of the component's ConfigboxBuyingOptions, which decides; this class only
 * asks it for the right person.
 *
 *  - The customer of the storefront session: ConfigboxBuyingOptions::forProduct() itself - the component's
 *    session is bound to the signed-in Magento customer (Observer\InitKenedo). Somebody not signed in counts as
 *    a member of ConfigBox's default customer group.
 *  - Another customer (a cart sent through REST or GraphQL with a customer token, where no storefront session
 *    stands behind it): their ConfigBox account and party, through the same two checks the component uses
 *    (ConfigboxCommerce2DirectOrder::getBlocker(), getQuoteRequestBlocker()).
 *
 * Asked by the product page (the buttons), by Model\BuyRequest\ConfigurationApplier (a ConfigBox product goes
 * into the cart only for somebody who may order it) and by Model\OrderBlocker (a cart that holds one is not
 * ordered by somebody who may not). Plain Magento products are never asked about.
 *
 * The session's customer is taken once, at the first question of the request: before Magento draws a page it
 * may cache, it takes the customer out of the session (Magento\Customer\Model\Layout\DepersonalizePlugin), and
 * the component's own answer depends on that session too. So Observer\BuyingOptionsContext asks at the start of
 * the request - for the person, and on a product page for its product - and the product page's block later
 * gets that answer from the memo.
 *
 * Open for everything in the back office (staff place orders for customers) and whenever ConfigBox cannot answer:
 * a failure here must not close the shop.
 */
class BuyingOptions
{
    /** @var ComponentBoot */
    private $boot;

    /** @var CustomerSession */
    private $customerSession;

    /** @var LoggerInterface */
    private $logger;

    /** @var array<string,object> Memo per customer and product for this request */
    private $answers = [];

    /** @var int|null The storefront session's customer, as the first question of the request found it */
    private $sessionCustomerId = null;

    public function __construct(ComponentBoot $boot, CustomerSession $customerSession, LoggerInterface $logger)
    {
        $this->boot = $boot;
        $this->customerSession = $customerSession;
        $this->logger = $logger;
    }

    /**
     * @param int      $cbProductId ConfigBox product id; 0 for the person alone
     * @param int|null $customerId  Magento customer id; null for the customer of the storefront session, 0 for
     *                              somebody not signed in
     * @return object {mayOrder, mayQuote, needsLogin (bool), orderBlocker, quoteBlocker, blockedMessage (string)}
     */
    public function forProduct(int $cbProductId, ?int $customerId = null)
    {
        if ($this->sessionCustomerId === null) {
            $this->sessionCustomerId = (int) $this->customerSession->getCustomerId();
        }
        $sessionCustomerId = $this->sessionCustomerId;
        $customerId = ($customerId === null) ? $sessionCustomerId : $customerId;
        $key = $customerId . ':' . $cbProductId;

        if (isset($this->answers[$key])) {
            return $this->answers[$key];
        }

        if (!$this->boot->ensure('the buying options, everything open')) {
            return self::open();
        }

        try {
            if (\KenedoPlatform::p()->isAdminArea()) {
                $answer = self::open();
            } elseif ($customerId === $sessionCustomerId) {
                $answer = \ConfigboxBuyingOptions::forProduct($cbProductId);
            } else {
                $answer = $this->forOtherCustomer($cbProductId, $customerId);
            }
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: could not tell what customer ' . $customerId . ' may do with product ' . $cbProductId . ', everything open: ' . $e->getMessage());
            $answer = self::open();
        }

        return $this->answers[$key] = $answer;
    }

    /**
     * @param int $cbProductId
     * @param int $customerId A Magento customer who is not the session's
     * @return object as forProduct()
     */
    protected function forOtherCustomer(int $cbProductId, int $customerId)
    {
        $answer = self::open();

        if (\ConfigboxCommerce2Settings::isEnabled() == false) {
            $answer->mayQuote = false;
            return $answer;
        }

        $cbUserId = $customerId > 0 ? (int) \ConfigboxUserHelper::getUserIdByPlatformUserId($customerId) : 0;
        $partyId = $customerId > 0 ? (int) \ConfigboxCommerce2Party::getPartyIdByPlatformUserId($customerId) : 0;

        $answer->orderBlocker = (string) \ConfigboxCommerce2DirectOrder::getBlocker(null, $partyId, $cbUserId);
        if ($answer->orderBlocker === '' && $cbProductId && \ConfigboxCommerce2DirectOrder::productsHidePrices([$cbProductId])) {
            $answer->orderBlocker = (string) \ConfigboxCommerce2DirectOrder::getPricesOnRequestSentence();
        }
        $answer->quoteBlocker = (string) \ConfigboxCommerce2DirectOrder::getQuoteRequestBlocker($cbUserId);

        $answer->mayOrder = ($answer->orderBlocker === '');
        $answer->mayQuote = ($answer->quoteBlocker === '');
        $answer->needsLogin = ($answer->mayQuote && $customerId <= 0 && !\ConfigboxGuestAccount::isAllowed(\ConfigboxGuestAccount::PURPOSE_QUOTE));
        if (!$answer->mayOrder && !$answer->mayQuote) {
            $answer->blockedMessage = $answer->quoteBlocker;
        }

        return $answer;
    }

    /**
     * @return object Everything open, no sentence
     */
    protected static function open()
    {
        return (object) [
            'mayOrder' => true,
            'mayQuote' => false,
            'needsLogin' => false,
            'orderBlocker' => '',
            'quoteBlocker' => '',
            'blockedMessage' => '',
        ];
    }
}
