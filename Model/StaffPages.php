<?php
namespace Rovexo\Cbx\Model;

/**
 * The storefront pages of people who act for the store: Approvals and Quotes (manual pricing). Who gets a
 * link to them - the one place that says so, for the page cache (Observer\StaffPagesContext) and the links
 * (Block\Account\StaffPageLink).
 *
 * The permission is the customer attribute "ConfigBox permissions" (cbx_permissions) - Magento's terms for
 * what Joomla's groups "Store approvers" and "Quote pricing" are. Not a customer group: a Magento customer
 * has exactly one, and it decides their prices. ConfigBox's own checks read it: mayDecideStore(), mayPrice().
 */
class StaffPages
{
    const APPROVALS = 'approvals';
    const QUOTE_PRICING = 'quote_pricing';

    /**
     * @return string[] The pages the signed-in customer may work with; none when ConfigBox cannot say
     */
    public function forCurrentCustomer(): array
    {
        try {
            if (!class_exists('ConfigboxCommerce2Settings') || !\KenedoPlatform::p()->getUserId() || !\ConfigboxCommerce2Settings::isEnabled()) {
                return [];
            }
            return array_keys(array_filter([
                self::APPROVALS => \ConfigboxApprovals::mayDecideStore(),
                self::QUOTE_PRICING => \ConfigboxQuotePricing::mayPrice(),
            ]));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @param string $page
     * @return string The title, in the store view's language, as in the menus of the other platforms
     */
    public function getTitle(string $page): string
    {
        return (string) \ConfigboxSetupMenu::getTitle($page);
    }

    /**
     * The page's plain address. Not KLink::getRoute(): that carries the visitor's form key, and the header
     * is kept in the page cache.
     *
     * @param string $page
     * @return string
     */
    public function getUrl(string $page): string
    {
        return ($page === self::APPROVALS)
            ? (string) \ConfigboxAgentAccessMail::storefrontUrl(\ConfigboxApprovals::getPageLink())
            : (string) \ConfigboxAgentAccessMail::storefrontUrl(\ConfigboxQuotePricing::getPageLink());
    }
}
