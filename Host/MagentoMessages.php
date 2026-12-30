<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KLog;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Message\ManagerInterface;
use Rovexo\CbxCore\Framework\Platform\Messages;
use Throwable;

/**
 * Messages for the next page the visitor sees, through Magento's message manager (the storefront's and the admin's message block
 * show them, also after a redirect). The types error, warning and notice are Magento's; anything else is a success message.
 * Magento escapes a plain message; one with markup goes as the module's complex message configboxText, which keeps links and simple
 * emphasis (Rovexo_Cbx::messages/text.phtml).
 *
 * Never fatal: on the console, or where Magento keeps no session, the message is dropped and the caller goes on.
 */
class MagentoMessages implements Messages
{
    public function sendSystemMessage(string $text, string $type = ''): void
    {
        if (PHP_SAPI === 'cli' || $text === '') {
            return;
        }

        try {
            $messages = ObjectManager::getInstance()->get(ManagerInterface::class);

            if (\str_contains($text, '<')) {
                $data = ['text' => $text];

                match ($type) {
                    'error' => $messages->addComplexErrorMessage('configboxText', $data),
                    'warning' => $messages->addComplexWarningMessage('configboxText', $data),
                    'notice' => $messages->addComplexNoticeMessage('configboxText', $data),
                    default => $messages->addComplexSuccessMessage('configboxText', $data),
                };

                return;
            }

            match ($type) {
                'error' => $messages->addErrorMessage($text),
                'warning' => $messages->addWarningMessage($text),
                'notice' => $messages->addNoticeMessage($text),
                default => $messages->addSuccessMessage($text),
            };
        } catch (Throwable $e) {
            KLog::log('sendSystemMessage on Magento failed: ' . $e->getMessage(), 'warning');
        }
    }
}
