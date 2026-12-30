<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KenedoObserver;
use KenedoPlatform;
use Rovexo\CbxCore\Framework\Http\CapturedResponse;
use Rovexo\CbxCore\Framework\Http\EmptyResponse;
use Rovexo\CbxCore\Framework\Http\FailureResponse;
use Rovexo\CbxCore\Framework\Http\FileResponse;
use Rovexo\CbxCore\Framework\Http\RedirectResponse;
use Rovexo\CbxCore\Framework\Http\Request;
use Rovexo\CbxCore\Framework\Http\Response;
use Rovexo\CbxCore\Framework\Http\ResponseDelivery;
use Rovexo\CbxCore\Framework\Platform\ErrorHandling;
use Rovexo\CbxCore\Framework\Platform\Messages;
use Rovexo\CbxCore\Framework\Platform\ResponseHead;

/**
 * Sends what CBX answered on Magento. The module's controllers (storefront, back office, /cbx-api) run the task through the kernel
 * and hand the response here. A redirect, a file, the output of a task that ended the request and an answer sent alone end the
 * process, as the platform class did: Magento's own response never goes out for them.
 *
 * A page inside Magento's page is the controller's to render (its layout block takes the output): takePage() gives it the body,
 * with the head applied.
 *
 * A store replaces it with `CbxCustom\...` through the customization folder's services, as every contract.
 */
class MagentoDelivery implements ResponseDelivery
{
    public function __construct(
        protected ResponseHead $head,
        protected Messages $messages,
        protected ErrorHandling $errorHandling
    ) {
    }

    public function deliver(Response $response): void
    {
        if ($response instanceof RedirectResponse) {
            $this->redirect($response);

            return;
        }

        if ($response instanceof FileResponse) {
            $this->sendFile($response);

            return;
        }

        if ($response instanceof CapturedResponse && $response->isComplete()) {
            $this->sendAlone($response);

            return;
        }

        if ($this->isForEverybody($response, \headers_list())) {
            $this->sendForEverybody($response);

            return;
        }

        if ($this->getOutputMode() !== Request::OUTPUT_PAGE) {
            $this->sendOnItsOwn($response);

            return;
        }

        // A dispatch of the store's own, with no layout of Magento's around it (/cbx-api's documents and files, a task of the back
        // office). Its type goes before the first byte, or the echo sends PHP's default text/html head
        $page = $this->takePage($response);
        $this->sendContentType();
        echo $page;
    }

    /**
     * The body for Magento's page, with the head applied: through the observers of onBeforeRender (not the answer to a failed task)
     * and the platform's template. '' when there is nothing to show.
     */
    public function takePage(Response $response): string
    {
        $this->applyHead($response);

        if ($response instanceof EmptyResponse || ($response instanceof CapturedResponse && $response->wasStreamed())) {
            return '';
        }

        $body = $response->getBody();

        if (!$response instanceof FailureResponse) {
            KenedoObserver::triggerEvent('onBeforeRender', [&$body]);
        }

        $output = KenedoPlatform::p()->getRenderedOutput($body);

        // The rest of the page is Magento's, with Magento's error handling
        $this->errorHandling->restoreErrorHandler();
        $this->errorHandling->restoreExceptionHandler();

        return (string) $output;
    }

    protected function redirect(RedirectResponse $response): void
    {
        if ($response->getMessage() !== '') {
            $this->messages->sendSystemMessage($response->getMessage(), $response->getMessageType());
        }

        // The other headers of the answer (a cookie of the task) go along
        $this->applyHeaders($response);

        // Hands the messages on to the next page (Magento's mage-messages cookie on the storefront) and ends the process. Links are
        // often written for HTML
        KenedoPlatform::p()->redirect(\str_replace('&amp;', '&', $response->getUrl()), $response->getStatus());
    }

    protected function sendFile(FileResponse $response): void
    {
        // What Magento or CBX printed until now is no part of the file
        while (\ob_get_level() > 0) {
            \ob_end_clean();
        }

        $response->send();
        $this->end();
    }

    /**
     * The output of a task that ended the request itself. Its head is where the task put it.
     */
    protected function sendAlone(CapturedResponse $response): void
    {
        if (!$response->wasStreamed()) {
            // The type the task set goes before a body that may be larger than the output buffer's chunk
            $this->sendContentType();
            echo $response->getBody();
        }

        // Sends the content type the task set, and ends the process
        KenedoPlatform::p()->endRequest();
    }

    /**
     * An answer of its own (an XHR, /cbx-api, a dialog's document): Magento builds no page for it.
     */
    protected function sendOnItsOwn(Response $response): void
    {
        $this->applyHead($response);

        if ($response instanceof EmptyResponse || ($response instanceof CapturedResponse && $response->wasStreamed())) {
            $this->end();
        }

        $body = $response->getBody();

        if (!$response instanceof FailureResponse) {
            KenedoObserver::triggerEvent('onBeforeRender', [&$body]);
        }

        // Before the first byte: a body larger than the output buffer's chunk sends the head as it stands
        $this->sendContentType();

        // tmpl/raw.php or, for a document of its own, tmpl/component.php with the page's stylesheets and scripts
        KenedoPlatform::p()->renderOutput($body);
        $this->end();
    }

    /**
     * Whether caches may keep the answer: it says so, Magento builds no page around it, and nobody but Magento's session has set a
     * cookie for it. Magento begins a session for everybody who asks; that cookie does not make the answer anybody's own.
     *
     * @param list<string> $headers What PHP is about to send
     */
    protected function isForEverybody(Response $response, array $headers): bool
    {
        if (\stripos($response->getHeadersToSend()['Cache-Control'] ?? '', 'public') === false) {
            return false;
        }

        if ($this->getOutputMode() !== Request::OUTPUT_ALONE) {
            return false;
        }

        $sessionCookie = \strtolower('Set-Cookie: ' . $this->getSessionName() . '=');

        foreach ($headers as $header) {
            if (\stripos($header, 'set-cookie:') === 0 && !\str_starts_with(\strtolower($header), $sessionCookie)) {
                return false;
            }
        }

        return true;
    }

    /**
     * An answer for everybody goes out with its own head, without the cookie of a session nobody needs and without the dates PHP's
     * session put there to keep it out of caches.
     */
    protected function sendForEverybody(Response $response): void
    {
        $body = $response->getBody();
        KenedoObserver::triggerEvent('onBeforeRender', [&$body]);

        while (\ob_get_level() > 0) {
            \ob_end_clean();
        }

        if (!\headers_sent()) {
            \header_remove('Set-Cookie');
            \header_remove('Expires');
            \header_remove('Pragma');
        }

        $response->setBody($body)->send();
        $this->end();
    }

    /**
     * Headers first, the status last: PHP answers 401 by itself for a header WWW-Authenticate and 302 for a Location, and only a
     * status set after them stands.
     */
    protected function applyHead(Response $response): void
    {
        $this->applyHeaders($response);

        // 200 is what Magento answers anyway
        if ($response->getStatus() !== 200) {
            $this->head->setResponseStatus($response->getStatus());
        }

        // HTML is what Magento's page is already; an answer on its own gets it from the platform's endRequest()/template
        if (!\in_array($response->getMimeType(), ['', 'text/html'], true)) {
            $this->head->setDocumentMimeType($response->getContentType() !== '' ? $response->getContentType() : $response->getMimeType());
        }

        if ($response->isPrivate()) {
            $this->head->markResponsePrivate();
        }
    }

    protected function applyHeaders(Response $response): void
    {
        // Also what the response says about keeping and listing it
        foreach ($response->getHeaders() + $response->getKeepingHeaders() as $name => $value) {
            if (!\in_array(\strtolower($name), ['content-type', 'location'], true)) {
                $this->head->setResponseHeader($name, $value);
            }
        }
    }

    /**
     * The type applyHead() or the task gave the answer, as the platform class's endRequest() sends it at the end: text and JSON or
     * XML with the charset. Sent before the body, because a body larger than the output buffer's chunk flushes it, and with it the
     * head as it stands then (PHP's default text/html).
     */
    protected function sendContentType(): void
    {
        $mime = (string) ($GLOBALS['document']['mimetype'] ?? '');

        if ($mime === '' || \headers_sent()) {
            return;
        }

        $textual = \str_starts_with($mime, 'text/') || \preg_match('#[/+](json|xml)$#', $mime) === 1;

        \header('Content-Type: ' . $mime . (($textual && !\str_contains($mime, ';')) ? '; charset=utf-8' : ''));
    }

    protected function getOutputMode(): string
    {
        return (string) KenedoPlatform::p()->getOutputMode();
    }

    protected function getSessionName(): string
    {
        $name = \session_name();

        return \is_string($name) && $name !== '' ? $name : 'PHPSESSID';
    }

    /**
     * Sends the content type the answer was given (the platform's endRequest()) and ends the process.
     */
    protected function end(): never
    {
        KenedoPlatform::p()->endRequest();

        exit();
    }
}
