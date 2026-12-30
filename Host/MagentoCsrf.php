<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Form\FormKey;
use Rovexo\CbxCore\Framework\Platform\Csrf;

/**
 * Magento's form key: Magento checks it on every POST of the front end and the admin before CBX sees the request.
 */
class MagentoCsrf implements Csrf
{
    public function getCsrfTokenName(): string
    {
        return 'form_key';
    }

    public function getCsrfTokenValue(): string
    {
        return (string) ObjectManager::getInstance()->get(FormKey::class)->getFormKey();
    }
}
