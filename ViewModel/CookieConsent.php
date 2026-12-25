<?php
namespace Rovexo\Cbx\ViewModel;

use Magento\Cookie\Helper\Cookie as CookieHelper;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Magento's cookie restriction mode and ConfigBox's cookie consent (templates/cookie-consent.phtml). Store-level facts only,
 * so a page from the full page cache holds for every visitor: whether the visitor allowed cookies is read in the browser.
 */
class CookieConsent implements ArgumentInterface
{
    /** @var CookieHelper */
    protected $cookies;

    /** @var StoreManagerInterface */
    protected $stores;

    public function __construct(CookieHelper $cookies, StoreManagerInterface $stores)
    {
        $this->cookies = $cookies;
        $this->stores = $stores;
    }

    /**
     * @return bool Whether Magento asks visitors before it stores cookies (Stores > Configuration > General > Web >
     *              Default Cookie Settings > Cookie Restriction Mode)
     */
    public function isRestrictionModeOn(): bool
    {
        return (bool) $this->cookies->isCookieRestrictionModeEnabled();
    }

    /**
     * @return array The options of the browser module Rovexo_Cbx/js/cookie-consent
     */
    public function getOptions(): array
    {
        return [
            'cookieName' => CookieHelper::IS_USER_ALLOWED_SAVE_COOKIE,
            'websiteId' => (int) $this->stores->getWebsite()->getId(),
            'categories' => ['statistics', 'marketing', 'external_media'],
        ];
    }
}
