<?php
namespace Rovexo\Cbx\Plugin\Acl;

use Magento\Framework\Acl\AclResource\Provider;
use Psr\Log\LoggerInterface;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Puts the permissions of the areas a store's customization adds (event onCbxPermissionAreas,
 * Rovexo\CbxCore\Access\Permissions) into Magento's tree of ACL resources, below Rovexo_Cbx::configbox, where
 * etc/acl.xml has the component's own. So Magento's role editor shows them, and keeps their rules when somebody saves
 * a role there: it writes a rule for every resource of the tree, and drops the rest.
 *
 * The resource of `deliveries:manage` is Rovexo_Cbx::perm_deliveries_manage (KenedoPlatformMagento2StaffRights::getResource()).
 *
 * When ConfigBox cannot boot, the tree stays as it is: a broken ConfigBox must not take Magento's role editor with it.
 *
 * Magento caches its ACL and its plugin list: after adding an area, a store flushes Magento's cache (bin/magento cache:flush)
 * and CBX's (configbox:cache:clear), as after any change of code. Until then the role editor does not show the area, and a
 * role saved there drops its rule.
 *
 * @see cbx docs/customization/com_configbox_permissions.md, "Areas of the store's own"
 */
class OwnAreas
{
    /** @var LoggerInterface */
    protected $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param Provider $subject
     * @param array $tree
     * @return array
     */
    public function afterGetAclResources(Provider $subject, $tree)
    {
        try {
            $own = $this->getOwnResources();
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: the permissions of the store\'s own areas are not in Magento\'s ACL: ' . $e->getMessage());
            return $tree;
        }

        return $own ? $this->addBelow((array) $tree, 'Rovexo_Cbx::configbox', $own) : $tree;
    }

    /**
     * @return array[] Resource nodes, as Magento's tree has them
     */
    protected function getOwnResources()
    {
        if (!class_exists('KenedoPlatformMagento2', false) || !defined('KENEDO_INIT_DONE')) {
            (new KenedoLoader())->initKenedo();
            \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
        }

        $permissions = \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Access\Permissions::class);
        $nodes = [];
        $order = 1000;

        foreach ($permissions->getAreas() as $area) {
            if (!$area->isOwn) {
                continue;
            }
            foreach ($area->levels as $level) {
                $permission = $permissions->of($area->name, $level);
                $nodes[] = [
                    'id' => 'Rovexo_Cbx::perm_' . str_replace(':', '_', $permission),
                    'title' => $permissions->getLabel($permission),
                    'sortOrder' => $order += 10,
                    'disabled' => false,
                    'children' => [],
                ];
            }
        }

        return $nodes;
    }

    /**
     * @param array $tree
     * @param string $parentId
     * @param array[] $nodes
     * @return array
     */
    protected function addBelow(array $tree, $parentId, array $nodes)
    {
        foreach ($tree as $index => $node) {
            if (isset($node['id']) && $node['id'] === $parentId) {
                $known = array_column($node['children'] ?? [], 'id');
                foreach ($nodes as $new) {
                    if (!in_array($new['id'], $known, true)) {
                        $tree[$index]['children'][] = $new;
                    }
                }
                return $tree;
            }
            if (!empty($node['children'])) {
                $tree[$index]['children'] = $this->addBelow($node['children'], $parentId, $nodes);
            }
        }
        return $tree;
    }
}
