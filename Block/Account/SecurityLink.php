<?php
namespace Rovexo\Cbx\Block\Account;

use Magento\Customer\Block\Account\SortLink;

/**
 * "Account security" in the customer account's navigation (layout customer_account.xml): ConfigBox's page
 * for the authenticator app, backup codes and passkeys - ConfigboxAccountSecurity::getPageUrl(), the
 * partner or customer area's Security tab for their members, else the page of its own.
 *
 * Shown only while account security is available on this store (the module's sign-in guard is installed
 * and the store offers it, ConfigboxAccountSecurity::isAvailable()). Nothing is shown when ConfigBox cannot
 * answer: an account page must not fail over a link.
 */
class SecurityLink extends SortLink
{
    /** @var string|null */
    private $configboxUrl;

    /**
     * @return string
     */
    public function getHref()
    {
        return (string) $this->getConfigboxUrl();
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
     * @return string '' while account security is not available
     */
    private function getConfigboxUrl(): string
    {
        if ($this->configboxUrl !== null) {
            return $this->configboxUrl;
        }

        $this->configboxUrl = '';

        try {
            if (class_exists('ConfigboxAccountSecurity') && \ConfigboxAccountSecurity::isAvailable()) {
                $this->configboxUrl = (string) \ConfigboxAccountSecurity::getPageUrl();
            }
        } catch (\Throwable $e) {
            $this->_logger->error('ConfigBox: no Account security link - ' . $e->getMessage());
        }

        return $this->configboxUrl;
    }
}
