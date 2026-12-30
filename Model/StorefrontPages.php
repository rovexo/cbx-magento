<?php
namespace Rovexo\Cbx\Model;

/**
 * ConfigBox's public storefront pages, for links in the store's own header and footer: the dealer locator, the
 * partner and customer areas and the two account requests. Magento has no storefront menu ConfigBox could add
 * them to (KenedoPlatform's createStorefrontMenuItem() is a stub here), so without these links a visitor
 * could reach none of them.
 *
 * A page is offered while the store has its feature switched on - the same switches ConfigboxSetupMenu reads
 * on the other platforms. They are store settings, the same for every visitor, so the links can stay in the
 * full page cache. The staff's pages (Approvals, Quotes) are not here: they are for the store's staff.
 */
class StorefrontPages
{
    const DEALER_LOCATOR = 'dealer_locator';
    const PARTNER_AREA = 'partner_area';
    const CUSTOMER_AREA = 'customer_area';
    const PARTNER_REQUEST = 'partner_request';
    const CUSTOMER_REQUEST = 'customer_request';

    /** The ConfigBox view of each page (for the "current page" check). */
    const VIEWS = [
        self::DEALER_LOCATOR => 'partnerlocator',
        self::PARTNER_AREA => 'commerce2partner',
        self::CUSTOMER_AREA => 'commerce2customer',
        self::PARTNER_REQUEST => 'commerce2partnerrequest',
        self::CUSTOMER_REQUEST => 'commerce2customerrequest',
    ];

    /**
     * @param string $page
     * @return bool Whether the store offers the page now; false when ConfigBox cannot say
     */
    public function isAvailable(string $page): bool
    {
        try {
            if (!class_exists('ConfigboxCommerce2Settings')) {
                return false;
            }
            switch ($page) {
                case self::DEALER_LOCATOR:
                    return (bool) \ConfigboxPartnerLocator::isEnabled();
                case self::PARTNER_AREA:
                case self::PARTNER_REQUEST:
                    return \ConfigboxCommerce2Settings::isEnabled() && \ConfigboxCommerce2Partner::isEnabled();
                case self::CUSTOMER_AREA:
                case self::CUSTOMER_REQUEST:
                    return \ConfigboxCommerce2Settings::isEnabled() && \ConfigboxCommerce2CustomerArea::isEnabled();
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    /**
     * @param string $page
     * @return string The title in the store view's language, as the other platforms' menus name the page
     */
    public function getTitle(string $page): string
    {
        switch ($page) {
            case self::PARTNER_REQUEST:
                return (string) \KText::_('COMMERCE2_PARTNER_TITLE_APPLY', 'Become a sales partner');
            case self::CUSTOMER_REQUEST:
                return (string) \KText::_('COMMERCE2_CUSTOMER_REQUEST_FORM_TITLE', 'Request a company account');
        }
        return (string) \ConfigboxSetupMenu::getTitle($page);
    }

    /**
     * The page's plain address - no form key, the links are cached.
     *
     * @param string $page
     * @return string
     */
    public function getUrl(string $page): string
    {
        $link = ($page === self::DEALER_LOCATOR)
            ? (string) \ConfigboxPartnerLocator::getLink()
            : 'index.php?option=com_configbox&view=' . (self::VIEWS[$page] ?? '');

        return (string) \ConfigboxAgentAccessMail::storefrontUrl($link);
    }
}
