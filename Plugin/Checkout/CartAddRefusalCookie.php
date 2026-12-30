<?php

namespace Rovexo\Cbx\Plugin\Checkout;

use Magento\Checkout\Controller\Cart\Add;
use Magento\Framework\Escaper;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Session\Config\ConfigInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\View\Element\Message\InterpretationStrategyInterface;
use Rovexo\Cbx\Model\BuyRequest\RefusalNote;

/**
 * The reason ConfigBox refused a configured product goes to the customer in the Ajax answer of Add to Cart itself, in
 * Magento's message cookie, instead of waiting in the session for the next page.
 *
 * Why: Magento answers a refused Ajax add with {"backUrl"} and leaves the notice in the session, for whichever request
 * takes it next. Magento_Theme's MessagePlugin takes notices out of the session for every answer that is not JSON and
 * puts them into the cookie mage-messages. On the product page Magento's own review/product/listAjax is such an answer,
 * and it is cacheable: on a page-cache MISS, PageCache\Kernel::process() removes every Set-Cookie of it, so the notice
 * leaves the session and reaches nobody (CBX 4.2 round, H02; also with an ordinary product and a guest, also with the
 * module's own observers switched off). The page loaded from backUrl is cacheable too and is depersonalized: it never
 * shows notices of the session itself.
 *
 * What it changes: only an Ajax add that ConfigurationApplier refused (RefusalNote), and only that one notice. It is
 * taken out of the session (any others there stay) and added to what mage-messages already holds, as MessagePlugin
 * writes it; {"backUrl"} stays, so the page is loaded anew and Magento's messages.js shows the reason and clears the
 * cookie. Every other add, and every add without Ajax, is Magento's.
 */
class CartAddRefusalCookie
{
    /** @var string Magento_Theme's MessagePlugin::MESSAGES_COOKIES_NAME */
    const COOKIE = 'mage-messages';

    /** @var string The class on the reason's text, by which js/refusal-reason.js finds it */
    const MARK = 'cb-refusal-reason';

    /** @var RefusalNote */
    protected $refusalNote;

    /** @var ManagerInterface */
    protected $messageManager;

    /** @var Escaper */
    protected $escaper;

    /** @var InterpretationStrategyInterface */
    protected $interpretation;

    /** @var CookieManagerInterface */
    protected $cookieManager;

    /** @var CookieMetadataFactory */
    protected $cookieMetadataFactory;

    /** @var ConfigInterface */
    protected $sessionConfig;

    /** @var Json */
    protected $serializer;

    public function __construct(
        RefusalNote $refusalNote,
        ManagerInterface $messageManager,
        Escaper $escaper,
        InterpretationStrategyInterface $interpretation,
        CookieManagerInterface $cookieManager,
        CookieMetadataFactory $cookieMetadataFactory,
        ConfigInterface $sessionConfig,
        Json $serializer
    ) {
        $this->refusalNote = $refusalNote;
        $this->messageManager = $messageManager;
        $this->escaper = $escaper;
        $this->interpretation = $interpretation;
        $this->cookieManager = $cookieManager;
        $this->cookieMetadataFactory = $cookieMetadataFactory;
        $this->sessionConfig = $sessionConfig;
        $this->serializer = $serializer;
    }

    /**
     * @param Add $subject
     * @param mixed $result
     *
     * @return mixed
     */
    public function afterExecute(Add $subject, $result)
    {
        $refusal = $this->refusalNote->take();
        if ($refusal === '' || !$subject->getRequest()->isAjax()) {
            return $result;
        }

        $message = $this->takeNotice($refusal);
        if ($message === null) {
            return $result;
        }

        try {
            // Marked for js/refusal-reason.js, which brings it into view; Magento's messages.js keeps a span's class
            $this->addToCookie([
                'type' => $message->getType(),
                'text' => '<span class="' . self::MARK . '">' . $this->interpretation->interpret($message) . '</span>',
            ]);
        } catch (\Exception $e) {
            // The cookie could not be written (too large): the notice goes back to the session, Magento's way
            $this->messageManager->addMessage($message);
        }

        return $result;
    }

    /**
     * Takes out of the session the one notice the cart controller made of this refusal: the last one with its text
     * (the controller escapes it once). Any other message waiting there stays.
     *
     * @param string $refusal
     *
     * @return MessageInterface|null
     */
    protected function takeNotice(string $refusal): ?MessageInterface
    {
        $messages = $this->messageManager->getMessages(false);
        $text = (string) $this->escaper->escapeHtml($refusal);

        $found = null;
        foreach ($messages->getItems() as $message) {
            if ((string) $message->getText() === $text) {
                $found = $message;
            }
        }
        if ($found === null) {
            return null;
        }

        $identifier = 'cbx_refusal_' . bin2hex(random_bytes(6));
        $found->setIdentifier($identifier);
        $messages->deleteMessageByIdentifier($identifier);

        return $found;
    }

    /**
     * As Magento_Theme's MessagePlugin writes it: what the cookie holds already, then this notice; one year, the
     * session's cookie path, readable by the page's script, SameSite Strict.
     *
     * @param array $notice ['type' => ..., 'text' => ...]
     */
    protected function addToCookie(array $notice): void
    {
        $held = [];
        $cookie = (string) $this->cookieManager->getCookie(self::COOKIE, '');
        if ($cookie !== '') {
            try {
                $held = (array) $this->serializer->unserialize($cookie);
            } catch (\InvalidArgumentException $e) {
                $held = [];
            }
        }
        $held[] = $notice;

        $metadata = $this->cookieMetadataFactory->createPublicCookieMetadata();
        $metadata->setDurationOneYear();
        $metadata->setPath($this->sessionConfig->getCookiePath());
        $metadata->setHttpOnly(false);
        $metadata->setSameSite('Strict');

        $this->cookieManager->setPublicCookie(self::COOKIE, $this->serializer->serialize($held), $metadata);
    }
}
