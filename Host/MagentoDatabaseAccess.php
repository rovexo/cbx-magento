<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Rovexo\CbxCore\Framework\Platform\DatabaseAccess;
use Rovexo\CbxCore\Framework\Platform\DatabaseCredentials;

/**
 * Magento's own database connection (app/etc/env.php, connection "default") and its table prefix.
 */
class MagentoDatabaseAccess implements DatabaseAccess
{
    protected ?DatabaseCredentials $credentials = null;

    public function getDbConnectionData(): DatabaseCredentials
    {
        if ($this->credentials === null) {
            $objectManager = ObjectManager::getInstance();
            $config = $objectManager->get(ResourceConnection::class)->getConnection('default')->getConfig();

            $this->credentials = new DatabaseCredentials(
                (string) ($config['host'] ?? ''),
                (string) ($config['username'] ?? ''),
                (string) ($config['password'] ?? ''),
                (string) ($config['dbname'] ?? ''),
                (string) $objectManager->get(DeploymentConfig::class)->get('db/table_prefix'),
                !empty($config['port']) ? (int) $config['port'] : null,
                !empty($config['unix_socket']) ? (string) $config['unix_socket'] : null,
            );
        }

        return $this->credentials;
    }
}
