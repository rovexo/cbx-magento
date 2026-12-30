<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KLog;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Mail\AddressConverter;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Magento\Framework\Mail\MimeInterface;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Magento\Framework\Mail\TransportInterfaceFactory;
use Magento\Store\Model\ScopeInterface;
use Rovexo\CbxCore\Framework\Platform\Mailer;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Throwable;

/**
 * CBX's mails go through Magento's own mail transport, the one the store's order and account mails take: SMTP modules, the "Disable
 * Email Communications" switch and mail logging all apply. The message is built from the framework's message classes as
 * Template\TransportBuilder::prepareMessage() builds a templated mail; CBX has its body ready, so there is no template.
 */
class MagentoMailer implements Mailer
{
    /**
     * The sender CBX mails fall back to while Store information has no sales address or name: the store's "General Contact"
     * (Stores > Configuration > General > Store Email Addresses).
     */
    public function getMailerFromName(): string
    {
        return $this->getStoreEmailIdentity('name');
    }

    public function getMailerFromEmail(): string
    {
        return $this->getStoreEmailIdentity('email');
    }

    /**
     * @param string $from Empty: the store's general contact (trans_email/ident_general)
     * @param string|list<string> $recipient One address, a comma-separated list or a list
     * @param string|list<string>|null $attachmentPath Absolute path(s) of files to attach
     * @return bool Whether the transport took the message
     */
    public function sendEmail(
        string $from,
        string $fromName,
        string|array $recipient,
        string $subject,
        string $body,
        bool $isHtml = false,
        string|array|null $cc = null,
        string|array|null $bcc = null,
        string|array|null $attachmentPath = null,
    ): bool {
        try {
            if (\trim($from) === '') {
                $config = $this->get(ScopeConfigInterface::class);
                $from = (string) $config->getValue('trans_email/ident_general/email', ScopeInterface::SCOPE_STORE);

                if (\trim($fromName) === '') {
                    $fromName = (string) $config->getValue('trans_email/ident_general/name', ScopeInterface::SCOPE_STORE);
                }
            }

            $from = \trim($from);
            $to = $this->addresses($recipient);

            if ($to === [] || \filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
                KLog::log('Mail "' . $subject . '" not sent: no valid recipient or sender address.', 'error');

                return false;
            }

            $converter = $this->get(AddressConverter::class);
            $partFactory = $this->get(MimePartInterfaceFactory::class);

            $parts = [$partFactory->create([
                'content' => $body,
                'type' => $isHtml ? MimeInterface::TYPE_HTML : MimeInterface::TYPE_TEXT,
            ])];

            $files = [];

            foreach ((array) $attachmentPath as $path) {
                if (!\is_string($path) || $path === '' || !\is_file($path) || !\is_readable($path)) {
                    continue;
                }

                $type = \function_exists('mime_content_type') ? \mime_content_type($path) : false;
                $file = [
                    'content' => (string) \file_get_contents($path),
                    'type' => $type ?: 'application/octet-stream',
                    'fileName' => \basename($path),
                ];
                $files[] = $file;
                $parts[] = $partFactory->create($file + [
                    'disposition' => MimeInterface::DISPOSITION_ATTACHMENT,
                    'encoding' => MimeInterface::ENCODING_BASE64,
                ]);
            }

            $sender = $converter->convert($from, ($fromName !== '') ? $fromName : null);
            $messageData = [
                'body' => $this->get(MimeMessageInterfaceFactory::class)->create(['parts' => $parts]),
                'to' => $converter->convertMany($to),
                'from' => [$sender],
                'replyTo' => [$sender],
                'subject' => \html_entity_decode($subject, ENT_QUOTES),
            ];

            if ($this->addresses($cc) !== []) {
                $messageData['cc'] = $converter->convertMany($this->addresses($cc));
            }

            if ($this->addresses($bcc) !== []) {
                $messageData['bcc'] = $converter->convertMany($this->addresses($bcc));
            }

            $message = $this->get(EmailMessageInterfaceFactory::class)->create($messageData);
            $this->keepAttachments($message, $files);
            $this->get(TransportInterfaceFactory::class)->create(['message' => $message])->sendMessage();

            return true;
        } catch (Throwable $e) {
            KLog::log('Mail "' . $subject . '" could not be sent through Magento: ' . $e->getMessage(), 'error');

            return false;
        }
    }

    /**
     * @param string|list<string>|null $value One address, a comma-separated list or a list
     * @return list<string> The valid addresses
     */
    protected function addresses(string|array|null $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        $list = \is_array($value) ? $value : \explode(',', $value);

        return \array_values(\array_filter(
            \array_map(static fn ($address): string => \trim((string) $address), $list),
            static fn (string $address): bool => $address !== '' && \filter_var($address, FILTER_VALIDATE_EMAIL) !== false
        ));
    }

    /**
     * Puts a mail's attachments back where Magento dropped them: since its mail classes build on Symfony (seen in 2.4.9),
     * MimeMessage keeps the first text part only and sends a mail without its files, silently. Does nothing where the message has all
     * its parts. Made from the files, not from Magento's parts: those turn a text file into mail text without a name.
     *
     * @param list<array{content: string, type: string, fileName: string}> $files
     */
    protected function keepAttachments(EmailMessageInterface $message, array $files): void
    {
        if ($files === [] || !\method_exists($message, 'getSymfonyMessage')) {
            return;
        }

        $symfonyMessage = $message->getSymfonyMessage();
        $body = $symfonyMessage->getBody();

        if (!$body || $body instanceof AbstractMultipartPart) {
            return;
        }

        $fileParts = \array_map(static fn (array $file): DataPart => new DataPart($file['content'], $file['fileName'], $file['type']), $files);

        $symfonyMessage->setBody(new MixedPart($body, ...$fileParts));
    }

    /**
     * @param string $field name or email
     */
    protected function getStoreEmailIdentity(string $field): string
    {
        try {
            return \trim((string) $this->get(ScopeConfigInterface::class)->getValue('trans_email/ident_general/' . $field, ScopeInterface::SCOPE_STORE));
        } catch (Throwable $e) {
            KLog::log('Could not read the store e-mail address: ' . $e->getMessage(), 'warning');

            return '';
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function get(string $class): object
    {
        return ObjectManager::getInstance()->get($class);
    }
}
