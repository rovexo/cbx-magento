<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Rovexo\CbxCore\Framework\Kernel;
use Rovexo\CbxCore\Framework\Platform\ResponseHead;

/**
 * What CBX says about the head of the answer goes to PHP: Magento's response sends PHP's headers along with its own.
 *
 * A task that says it here says it for its own response too.
 */
class MagentoResponseHead implements ResponseHead
{
    public function __construct(protected Kernel $kernel)
    {
    }

    public function setResponseStatus(int $status): void
    {
        $this->kernel->getPendingResponse()?->setStatus($status);

        \http_response_code($status);
    }

    public function setResponseHeader(string $name, string $value): void
    {
        $this->kernel->getPendingResponse()?->setHeader($name, $value);

        if (!\headers_sent()) {
            \header($name . ': ' . $value);
        }
    }

    /**
     * Kept until the answer goes out alone (KenedoPlatformMagento2::endRequest() sends it): a storefront page that Magento renders
     * sets no Content-Type of its own, and sending it here would label a page as JSON when a task set it in the wrong output mode.
     */
    public function setDocumentMimeType(string $mimeType): void
    {
        $this->kernel->getPendingResponse()?->setContentType($mimeType);

        $GLOBALS['document']['mimetype'] = $mimeType;
    }

    /**
     * Magento decides per page whether its full page cache may keep it, from the page's layout and before CBX runs: the module's
     * layouts keep CBX's own pages out (layout/configbox_index_index.xml).
     */
    public function markResponsePrivate(): void
    {
    }
}
