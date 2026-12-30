<?php

namespace Rovexo\Cbx\Model\BuyRequest;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * The reason ConfigurationApplier gave when it refused a configured product in this request, for the cart's Add
 * controller to hand to the customer in its own answer (Plugin\Checkout\CartAddRefusalCookie).
 *
 * One shared instance that lives for one request: it is emptied after use and, in a long-running worker
 * (Magento's application server), by _resetState() between requests.
 */
class RefusalNote implements ResetAfterRequestInterface
{
    /** @var string The refusal's text as the cart controller sees it (LocalizedException::getMessage()), '' for none */
    protected $text = '';

    public function note(string $text): void
    {
        $this->text = $text;
    }

    /** @return string The noted text, and the note is emptied */
    public function take(): string
    {
        $text = $this->text;
        $this->text = '';

        return $text;
    }

    public function _resetState(): void
    {
        $this->text = '';
    }
}
