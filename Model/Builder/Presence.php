<?php
namespace Rovexo\Cbx\Model\Builder;

use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\App\Response\Http as HttpResponse;

/**
 * Whether this storefront request belongs to an open product builder (ConfigboxBuilderSession, CBX 4.1), and what
 * Magento's full page cache has to do about it.
 *
 * A builder's pages show drafts, a bar and the assistant's panel: they must neither come from the page cache nor go
 * into it. Two things see to that, for the built-in cache and Varnish alike:
 * - the HTTP context value CONTEXT_KEY gives a builder's browser an X-Magento-Vary cookie of its own, so it never
 *   gets a visitor's cached page (Observer\BuilderContext on every request, and at once when the builder opens or
 *   closes: Model\ComponentObserver\BuilderCache, because builder::open ends with a redirect that never reaches
 *   Magento's response);
 * - Plugin\Layout\BuilderNotCacheable makes the layout not cacheable, so Magento sends no-cache headers and nothing
 *   is stored under that cookie.
 */
class Presence
{
    const CONTEXT_KEY = 'cbx_builder';

    /** @var HttpContext */
    private $httpContext;

    /** @var HttpResponse */
    private $response;

    public function __construct(HttpContext $httpContext, HttpResponse $response)
    {
        $this->httpContext = $httpContext;
        $this->response = $response;
    }

    /** @return bool Whether a builder is open for this browser. False before CBX 4.1 and on any failure. */
    public function isOpen(): bool
    {
        try {
            return class_exists('ConfigboxBuilderSession') && \ConfigboxBuilderSession::isActive();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Puts the builder into the HTTP context (or takes it out). */
    public function updateContext(): void
    {
        $this->httpContext->setValue(self::CONTEXT_KEY, $this->isOpen() ? '1' : '', '');
    }

    /** As updateContext(), and sends the X-Magento-Vary cookie now: for a request that ends without Magento's response. */
    public function sendContextNow(): void
    {
        $this->updateContext();
        try {
            $this->response->sendVary();
        } catch (\Throwable $e) {
            \KLog::log('Could not set Magento\'s page cache cookie for the product builder: ' . $e->getMessage(), 'warning');
        }
    }
}
