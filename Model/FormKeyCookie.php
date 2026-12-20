<?php
namespace Rovexo\Cbx\Model;

use Magento\Framework\App\PageCache\FormKey as CookieFormKey;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Session\Config\ConfigInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;

/**
 * Gives a visitor without a form_key cookie the one that holds their session's form key.
 *
 * Without the cookie Magento's page-cache script (Magento_PageCache/js/form-key-provider) invents a key, and on
 * the next request core's RegisterFormKeyFromCookie makes that invented key the session's: what was printed into
 * a form before is stale then. Two moments need it: a visitor's first ConfigBox page, and a sign-in without a
 * page load, at which Magento throws key and cookie away (Magento\PageCache\Observer\FlushFormKey).
 * Cookie settings as core's own RegisterFormKeyFromCookie writes them.
 */
class FormKeyCookie
{
    /** @var CookieFormKey */
    protected $cookieFormKey;
    /** @var FormKey */
    protected $formKey;
    /** @var ConfigInterface */
    protected $sessionConfig;
    /** @var CookieMetadataFactory */
    protected $metadataFactory;

    public function __construct(
        CookieFormKey $cookieFormKey,
        FormKey $formKey,
        ConfigInterface $sessionConfig,
        CookieMetadataFactory $metadataFactory
    ) {
        $this->cookieFormKey = $cookieFormKey;
        $this->formKey = $formKey;
        $this->sessionConfig = $sessionConfig;
        $this->metadataFactory = $metadataFactory;
    }

    /**
     * @return void
     */
    public function share(): void
    {
        if ($this->cookieFormKey->get()) {
            return;
        }

        $metadata = $this->metadataFactory->createPublicCookieMetadata();
        $metadata->setDomain($this->sessionConfig->getCookieDomain());
        $metadata->setPath($this->sessionConfig->getCookiePath());
        $metadata->setSecure($this->sessionConfig->getCookieSecure());
        $metadata->setSameSite('Lax');
        $lifetime = $this->sessionConfig->getCookieLifetime();
        if ($lifetime !== 0) {
            $metadata->setDuration($lifetime);
        }
        $this->cookieFormKey->set($this->formKey->getFormKey(), $metadata);
    }
}
