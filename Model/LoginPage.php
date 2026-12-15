<?php
namespace Rovexo\Cbx\Model;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Url\DecoderInterface;
use Magento\Framework\UrlInterface;

/**
 * The store's setting "Sign-in page" (ConfigBox Settings > Customer sign-in), as Magento's side reads it.
 *
 * With `login_page = configbox`, the storefront's ways to a login lead to ConfigBox's sign-in page
 * (view=user&layout=login). It signs into Magento as well (KenedoPlatform::login(): a real customer
 * session). The header's Sign In and every guest redirect to customer/account/login are among them.
 * With `platform` (the default an updating Magento install keeps, migration 3.8.69), nothing changes.
 *
 * What stays Magento's in both settings: the checkout's inline sign-in (email step, authentication
 * popup, customer/ajax/login) and forgot / reset password - they are part of Magento's checkout and
 * account flows and post to Magento's own endpoints.
 *
 * Every method answers "leave Magento alone" when ConfigBox cannot be asked (not initialised, CLI, an
 * exception): a broken setting must never cost a customer the way to sign in.
 *
 * @see \ConfigboxLoginHelper
 * @see \Rovexo\Cbx\Plugin\Customer\LoginPageUrl
 * @see \Rovexo\Cbx\Plugin\Customer\LoginPageRedirect
 */
class LoginPage
{
    /** @var UrlInterface */
    private $urlBuilder;

    /** @var DecoderInterface */
    private $urlDecoder;

    /** @var CustomerSession */
    private $customerSession;

    /** @var bool|null */
    private $usesOwnPage;

    /** @var bool */
    private $deciding = false;

    public function __construct(UrlInterface $urlBuilder, DecoderInterface $urlDecoder, CustomerSession $customerSession)
    {
        $this->urlBuilder = $urlBuilder;
        $this->urlDecoder = $urlDecoder;
        $this->customerSession = $customerSession;
    }

    /**
     * @return bool Whether customers sign in on ConfigBox's page
     */
    public function usesOwnPage(): bool
    {
        if ($this->usesOwnPage !== null) {
            return $this->usesOwnPage;
        }

        // Re-entry: ConfigboxLoginHelper asks KenedoPlatform::getPlatformLoginLink() whether the platform
        // has a login page at all, and on Magento that is Customer\Model\Url::getLoginUrl() - this
        // plugin's own subject. Inside that question the answer is Magento's plain link.
        if ($this->deciding) {
            return false;
        }

        $this->deciding = true;
        try {
            $this->usesOwnPage = class_exists(\ConfigboxLoginHelper::class) && \ConfigboxLoginHelper::usesOwnLoginPage();
        } catch (\Throwable $e) {
            $this->usesOwnPage = false;
        } finally {
            $this->deciding = false;
        }
        return $this->usesOwnPage;
    }

    /**
     * ConfigBox's sign-in page, coming back to $returnUrl (checked by ConfigboxLoginHelper: only an
     * address of this store survives).
     *
     * @param string $returnUrl
     * @return string '' when it cannot be built
     */
    public function ownLoginUrl(string $returnUrl = ''): string
    {
        try {
            return (string) \ConfigboxLoginHelper::getOwnLoginUrl($returnUrl);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * ConfigBox's sign-in page coming back to the checkout - for the checkout's own ways to sign in (its
     * "Sign In" button, the mini cart's sign-in popup), while customers sign in on ConfigBox's page.
     *
     * @return string '' while the setting is Magento's login
     */
    public function checkoutSignInUrl(): string
    {
        if (!$this->usesOwnPage()) {
            return '';
        }
        return $this->ownLoginUrl((string) $this->urlBuilder->getUrl('checkout'));
    }

    /**
     * Where somebody without an account opens one, when that is not Magento's registration: the company
     * account request, where company accounts are given on request.
     *
     * @return string '' to keep Magento's customer/account/create
     */
    public function ownRegisterUrl(): string
    {
        try {
            if (\ConfigboxCommerce2Settings::isEnabled() && \ConfigboxCommerce2CustomerArea::isOnRequest()) {
                return (string) \KLink::getShareableRoute(\ConfigboxCommerce2CustomerArea::getRequestLink());
            }
        } catch (\Throwable $e) {
            return '';
        }
        return '';
    }

    /**
     * The way back a Magento login address carries: its `referer` parameter (Magento's url-safe base64),
     * else the page the customer session remembered before it sent a guest to sign in.
     *
     * @param string $referer The `referer` parameter, encoded
     * @return string '' for none
     */
    public function returnUrlFrom(string $referer): string
    {
        if ($referer !== '') {
            $decoded = (string) $this->urlDecoder->decode($referer);
            if ($decoded !== '') {
                return $decoded;
            }
        }
        return (string) $this->customerSession->getBeforeAuthUrl();
    }

    /**
     * The `referer` parameter of a Magento login address, '' for none.
     *
     * @param string $loginUrl
     * @return string
     */
    public function refererOf(string $loginUrl): string
    {
        if (preg_match('#/referer/([^/?]+)#', $loginUrl, $match)) {
            return $match[1];
        }
        $query = (string) parse_url($loginUrl, PHP_URL_QUERY);
        parse_str($query, $params);
        return isset($params['referer']) ? (string) $params['referer'] : '';
    }
}
