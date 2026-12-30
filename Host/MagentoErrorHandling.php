<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Rovexo\CbxCore\Framework\Platform\ErrorHandling;

/**
 * Magento handles PHP's errors and exceptions itself (in developer mode a warning becomes an exception, and its error pages and
 * reports stay as they are): CBX sets no handlers of its own here.
 */
class MagentoErrorHandling implements ErrorHandling
{
    public function setErrorHandler(callable $handler): ?callable
    {
        return null;
    }

    public function restoreErrorHandler(): void
    {
    }

    public function setExceptionHandler(callable $handler): void
    {
    }

    public function restoreExceptionHandler(): void
    {
    }
}
