<?php
namespace Rovexo\Cbx\Block\Account;

use Magento\Customer\Block\Account\SortLink;

/**
 * "Account security" in the customer account's navigation (layout customer_account.xml): ConfigBox's page
 * for the authenticator app, backup codes and passkeys - ConfigboxAccountSecurity::getPageUrl(), the
 * partner or customer area's Security tab for their members, else the page of its own.
 *
 * Shown whenever ConfigBox offers its Account page (ConfigboxAccountSecurity::isAccountPageOffered(), always
 * unless a customization says otherwise): it carries "Your data", the GDPR data download, on every store, and
 * the second sign-in step and passkeys where ConfigboxAccountSecurity::isAvailable(). Without those the link
 * reads "Your data" instead of the layout's "Account security". Nothing is shown when ConfigBox cannot answer:
 * an account page must not fail over a link.
 */
class SecurityLink extends SortLink
{
    /** @var string|null */
    protected $configboxUrl;

    /** @var bool */
    protected $securityAvailable = false;

    /**
     * @return string
     */
    public function getHref()
    {
        return (string) $this->getConfigboxUrl();
    }

    /**
     * @return \Magento\Framework\Phrase|string
     */
    public function getLabel()
    {
        $this->getConfigboxUrl();
        return $this->securityAvailable ? parent::getLabel() : __('Your data');
    }

    /**
     * @return string
     */
    protected function _toHtml()
    {
        if ($this->getConfigboxUrl() === '') {
            return '';
        }
        return parent::_toHtml();
    }

    /**
     * @return string '' while ConfigBox offers no Account page
     */
    protected function getConfigboxUrl(): string
    {
        if ($this->configboxUrl !== null) {
            return $this->configboxUrl;
        }

        $this->configboxUrl = '';

        try {
            if (class_exists('ConfigboxAccountSecurity') && \ConfigboxAccountSecurity::isAccountPageOffered()) {
                $this->configboxUrl = (string) \ConfigboxAccountSecurity::getPageUrl();
                $this->securityAvailable = (bool) \ConfigboxAccountSecurity::isAvailable();
            }
        } catch (\Throwable $e) {
            $this->_logger->error('ConfigBox: no Account security link - ' . $e->getMessage());
        }

        return $this->configboxUrl;
    }
}
