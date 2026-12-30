<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Rovexo\CbxCore\Framework\Database\Database;
use Rovexo\CbxCore\Framework\Platform\AccountGroups;

/**
 * Magento's customer groups, which a customer group of CBX can stand for: a customer's account is put into it, and with
 * it into the group's tax class. The table name comes from Magento, with a shop's table prefix.
 */
class MagentoAccountGroups implements AccountGroups
{
    public function __construct(protected Database $database)
    {
    }

    /**
     * Without the group 0 ("NOT LOGGED IN"): no account can be in it, and 0 is "none selected" in the form.
     */
    public function getAccountGroups(): array
    {
        return \array_map(
            static fn (array $row): object => (object) $row,
            $this->database->getRows('SELECT `customer_group_id` AS `id`, `customer_group_code` AS `title` FROM `' . ObjectManager::getInstance()->get(ResourceConnection::class)->getTableName('customer_group') . '` WHERE `customer_group_id` > 0 ORDER BY `customer_group_id`')
        );
    }
}
