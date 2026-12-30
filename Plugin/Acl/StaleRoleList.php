<?php
namespace Rovexo\Cbx\Plugin\Acl;

use Magento\Authorization\Model\Acl\Loader\Role as RoleLoader;
use Magento\Authorization\Model\Acl\Loader\Rule as RuleLoader;
use Magento\Framework\Acl\Builder;
use Magento\Framework\Acl\Data\CacheInterface;
use Psr\Log\LoggerInterface;

/**
 * Heals Magento's access list when its cached list of roles is older than its rules.
 *
 * Magento 2.4.9 caches the roles and the rules apart (Loader\Role: authorization_role_cached_data, Loader\Rule:
 * authorization_rule_cached_data and one entry per role). A request that read the roles from the database just before a
 * new role was committed can write that old list into the cache after the save cleaned it. From then on every build of
 * the access list meets a rule of a role it does not know and throws "Could not create an acl object: Role 'N' not
 * found", for every admin user, until the next cache clean. On the test server that lasted minutes.
 *
 * On exactly that error, once per process, this removes the cached roles and rules (by key: a clean by tag can be seen
 * late in the same process), drops the half-filled list Builder keeps after a failed build, and builds once more. A
 * second failure is thrown as Magento throws it, and the half-filled list is dropped again: never a list built from a
 * failure, never a right because of one. Every other error goes through unchanged. A normal request pays nothing but
 * the call itself.
 *
 * It logs one line, without user data, each time it steps in.
 */
class StaleRoleList
{
    const ROLE_NOT_FOUND = "/^Could not create an acl object: Role '([^']*)' not found/";

    /** @var CacheInterface */
    protected $aclDataCache;

    /** @var LoggerInterface */
    protected $logger;

    /** @var bool Whether this process has had its one more try */
    protected $tried = false;

    public function __construct(CacheInterface $aclDataCache, LoggerInterface $logger)
    {
        $this->aclDataCache = $aclDataCache;
        $this->logger = $logger;
    }

    /**
     * @param Builder $subject
     * @param callable $proceed
     * @return \Magento\Framework\Acl
     */
    public function aroundGetAcl(Builder $subject, callable $proceed)
    {
        try {
            return $proceed();
        } catch (\LogicException $e) {
            if (!preg_match(self::ROLE_NOT_FOUND, $e->getMessage(), $match)) {
                throw $e;
            }
            if ($this->tried) {
                // Built once more in this process already: drop the half-filled list here as well, then throw as Magento does
                $subject->resetRuntimeAcl();
                throw $e;
            }
        }

        $this->tried = true;
        $this->forget($match[1]);
        $subject->resetRuntimeAcl();
        $this->logger->warning(sprintf(
            "ConfigBox: Magento's cached list of roles lacked role %s; the access list was cleared and built again",
            $match[1]
        ));

        try {
            return $proceed();
        } catch (\Throwable $again) {
            $subject->resetRuntimeAcl();
            throw $again;
        }
    }

    /**
     * Removes the cached roles and rules by key, then cleans by tag for the entries of other roles
     *
     * @param string $roleId The role the build did not find
     */
    protected function forget($roleId)
    {
        $this->aclDataCache->remove(RoleLoader::ACL_ROLES_CACHE_KEY);
        $this->aclDataCache->remove(RuleLoader::ACL_RULE_CACHE_KEY);
        $this->aclDataCache->remove(hash('sha256', RuleLoader::ACL_RULE_CACHE_KEY . '_' . $roleId));
        $this->aclDataCache->clean();
    }
}
