<?php

namespace Rovexo\Cbx\Model\AccountOrders;

use Magento\Framework\App\ResourceConnection;

/**
 * Ties the members of ConfigBox buying companies to their Magento customer, where ConfigBox does not know it yet: the
 * customer area lists the orders of a company's members by their customer (Host\MagentoAccountOrders), and a member
 * without one counts for nothing there.
 *
 * Only where it is certain: the member's e-mail address is that of exactly one confirmed Magento customer, and no
 * other ConfigBox person names that customer already. Everything else is left as it is and reported, for the store to
 * decide. Nothing is ever undone or moved from one customer to another.
 *
 * Run by `bin/magento configbox:company-members:link` (looks only, --apply writes) and once on the upgrade that
 * brought it (Setup\Patch\Data\LinkCompanyMembersToCustomers).
 */
class MemberAccounts
{
    public const LINKED = 'linked';
    public const NO_EMAIL = 'no e-mail address';
    public const NO_CUSTOMER = 'no confirmed customer with that e-mail address';
    public const SEVERAL = 'several customers with that e-mail address';
    public const TAKEN = 'the customer belongs to another ConfigBox person';

    /** @var ResourceConnection */
    protected $resource;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * @param bool $apply false: only say what would be done
     * @return list<array{party: int, name: string, email: string, company: string, customer: int, outcome: string}>
     */
    public function link(bool $apply): array
    {
        $db = $this->resource->getConnection();
        $party = $this->resource->getTableName('cbx_party');
        $relation = $this->resource->getTableName('cbx_party_relationship');
        $customers = $this->resource->getTableName('customer_entity');

        if (!$db->isTableExists($party) || !$db->isTableExists($relation)) {
            return [];
        }

        // The members of a buying company now (Rovexo\CbxCore\Customer\BuyingCompanies\Memberships), without a customer
        $members = $db->fetchAll(
            "SELECT DISTINCT p.id, p.display_name, c.display_name AS company,
                COALESCE(p.email, '') AS email
            FROM {$relation} AS r
            JOIN {$party} AS p ON p.id = r.from_party_id
            JOIN {$party} AS c ON c.id = r.to_party_id
            WHERE r.relation = 'works_at' AND r.role IS NOT NULL AND (r.valid_to IS NULL OR r.valid_to > UTC_TIMESTAMP())
              AND p.kind = 'person' AND (p.platform_user_id IS NULL OR p.platform_user_id = 0)
            ORDER BY p.id"
        );

        $report = [];
        foreach ($members as $member) {
            $email = trim((string) $member['email']);
            $row = ['party' => (int) $member['id'], 'name' => (string) $member['display_name'], 'email' => $email, 'company' => (string) $member['company'], 'customer' => 0, 'outcome' => self::NO_EMAIL];

            if ($email !== '') {
                $found = $db->fetchCol($db->select()->from($customers, ['entity_id'])->where('email = ?', $email)->where('confirmation IS NULL'));
                if (\count($found) === 0) {
                    $row['outcome'] = self::NO_CUSTOMER;
                } elseif (\count($found) > 1) {
                    $row['outcome'] = self::SEVERAL;
                } else {
                    $row['customer'] = (int) $found[0];
                    $taken = (int) $db->fetchOne($db->select()->from($party, ['COUNT(*)'])->where('platform_user_id = ?', $row['customer']));
                    if ($taken > 0) {
                        $row['outcome'] = self::TAKEN;
                    } else {
                        $row['outcome'] = self::LINKED;
                        if ($apply) {
                            $db->update(
                                $party,
                                ['platform_user_id' => $row['customer'], 'updated_at' => gmdate('Y-m-d H:i:s')],
                                ['id = ?' => $row['party'], '(platform_user_id IS NULL OR platform_user_id = 0)']
                            );
                        }
                    }
                }
            }

            $report[] = $row;
        }

        return $report;
    }
}
