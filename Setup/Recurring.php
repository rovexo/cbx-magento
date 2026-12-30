<?php

namespace Rovexo\Cbx\Setup;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Setup\InstallSchemaInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Filesystem\Driver\File;
use Rovexo\Cbx\Model\Acl\CapabilityGrant;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Class Recurring
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class Recurring implements InstallSchemaInterface
{
    protected $_directoryList;

    protected $_file;

    /** @var State */
    protected $_state;

    /** @var CapabilityGrant */
    protected $_capabilityGrant;

    /**
     * Recurring constructor.
     *
     * @param DirectoryList $directoryList DirectoryList object
     * @param File $file
     * @param State $state
     * @param CapabilityGrant $capabilityGrant
     */
    public function __construct(
        DirectoryList $directoryList,
        File $file,
        State $state,
        CapabilityGrant $capabilityGrant
    ) {
        $this->_directoryList = $directoryList;
        $this->_file = $file;
        $this->_state = $state;
        $this->_capabilityGrant = $capabilityGrant;
    }

    /**
     * Implementation of install()
     *
     * @param SchemaSetupInterface $setup SchemaSetup object
     * @param ModuleContextInterface $context Context object
     *
     * @return void
     */
    public function install(
        SchemaSetupInterface $setup,
        ModuleContextInterface $context
    ) {
        // ConfigBox starts first: a library that does not belong to this module (files copied by hand, a half-done update)
        // refuses to start, and setup:upgrade ends here, before anything below writes to Magento's tables. Started in the same
        // area as the migrations below, for the reason given there.
        try {
            $this->_inSetupArea(function () {
                (new KenedoLoader())->initKenedo();
            });
        } catch (\Throwable $e) {
            $this->_restoreSchemaVersion($setup, $context);
            throw $e;
        }

        $this->_carryStoreModuleNames($setup);
        $this->_carryOwnRightNames($setup);

        // setup:upgrade runs without an area, and ConfigBox asks for one while it migrates (its settings,
        // the platform's isAdminArea()): "Area code is not set" left the stored settings unread and a
        // migration skipping a model. Migrations are back-office work, so they run as adminhtml - emulated,
        // so the area is unset again for whatever setup:upgrade runs next. When an area is set already
        // (a caller that set one itself), it is left as it is.
        $this->_inSetupArea(function () use ($setup) {
            $this->_applyCbUpgrades($setup);
        });
    }

    /**
     * Magento stores the module's new schema version before it runs the recurring steps, so a refused start would leave
     * the version of the new files in setup_module. With the old files back, Magento would then answer every page with
     * "Please update your modules", and a repeated setup:upgrade with the old files would not lower it - although the
     * refusal tells the owner that nothing was changed. So the version is put back to the one this run started from
     * ($context->getVersion(), read before Magento wrote the new one); a new installation had none, and its row goes.
     *
     * @param SchemaSetupInterface $setup SchemaSetup object
     * @param ModuleContextInterface $context Context object
     *
     * @return void
     */
    protected function _restoreSchemaVersion($setup, $context)
    {
        $connection = $setup->getConnection();
        $table = $setup->getTable('setup_module');
        $where = ['module = ?' => 'Rovexo_Cbx'];
        $before = (string) $context->getVersion();

        if ($before === '') {
            $connection->delete($table, $where + ['data_version IS NULL']);
            return;
        }

        $connection->update($table, ['schema_version' => $before], $where);
    }

    /**
     * Runs the step as adminhtml, emulated, when no area is set (setup:upgrade); in the caller's area when one is.
     */
    protected function _inSetupArea(callable $step)
    {
        try {
            $hasArea = (string) $this->_state->getAreaCode() !== '';
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $hasArea = false;
        }

        if ($hasArea) {
            $step();
            return;
        }

        $this->_state->emulateAreaCode(Area::AREA_ADMINHTML, $step);
    }

    /**
     * Trigger's CB's upgrade process (using M2's setup connection)
     * @param SchemaSetupInterface $setup SchemaSetup object
     */
    /**
     * The roles' rights as CBX's update of the permissions (3.8.950) has to find them. That update runs in
     * _applyCbUpgrades(), in this schema step, and only once; Magento runs the data patches after it. A shop that
     * comes from CBX 3 still has its rights under the old module name (Rovexo_Configbox::*, renamed by the data
     * patch MoveFromRovexoConfigbox) and lacks the rights CBX 4.0 gave every role that opens CBX
     * (GrantConfigbox*ToRoles): without both, no role would be recognised and nobody would get a permission.
     * So both are done here first. Both do nothing a second time.
     *
     * @param SchemaSetupInterface $setup SchemaSetup object
     *
     * @return void
     */
    protected function _carryOwnRightNames($setup)
    {
        $connection = $setup->getConnection();
        $rules = $setup->getTable('authorization_rule');

        // The first setup:upgrade of a new shop runs this before Magento's own tables are there
        if (!$connection->isTableExists($rules) || !$connection->isTableExists($setup->getTable('authorization_role'))) {
            return;
        }

        // The table has no unique key: a role that holds a right under both names has it twice, which counts once
        $connection->query(
            "UPDATE `{$rules}` SET `resource_id` = REPLACE(`resource_id`, ?, ?) WHERE INSTR(`resource_id`, ?) = 1",
            ['Rovexo_Configbox::', 'Rovexo_Cbx::', 'Rovexo_Configbox::']
        );

        foreach (['settings', 'approvals', 'price_quotes'] as $capability) {
            $this->_capabilityGrant->grant($capability);
        }
    }

    protected function _applyCbUpgrades($setup)
    {

        $connection = $setup->getConnection();

        // Init Kenedo (which leads to CB's upgrade helper running and setting up the tables)
        $kenedo = new KenedoLoader();
        $kenedo->initKenedo();
        \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
        $kenedo->changeDbConnection($connection);
        $kenedo->applyUpdates();
    }

    /**
     * A store's own module changed its name with CBX 4 (Rovexo_ConfigboxCustomizations is Rovexo_CbxCustomizations).
     * Magento keeps the names of its classes and rights in the database: the source model of a customer or product
     * attribute the store added, the rights of an admin role. Without the new names the attribute's form stops with
     * "Class ... does not exist" and the role loses the right.
     *
     * On every setup:upgrade, not a patch: a store may rename its module later than it takes in CBX 4. Nothing is
     * done while the old module is still there. The store's own data patches are not touched here - Magento has read
     * the list of applied ones by now - they name their old class in getAliases().
     *
     * @param SchemaSetupInterface $setup SchemaSetup object
     *
     * @return void
     */
    protected function _carryStoreModuleNames($setup)
    {
        $registrar = new ComponentRegistrar();

        if ($registrar->getPath(ComponentRegistrar::MODULE, 'Rovexo_CbxCustomizations') === null
            || $registrar->getPath(ComponentRegistrar::MODULE, 'Rovexo_ConfigboxCustomizations') !== null
        ) {
            return;
        }

        $connection = $setup->getConnection();
        $attributes = $setup->getTable('eav_attribute');

        // The first setup:upgrade of a new shop runs this before Magento's own tables are complete
        if ($connection->isTableExists($attributes)) {
            foreach (['source_model', 'backend_model', 'frontend_model', 'attribute_model'] as $column) {
                $connection->query(
                    "UPDATE `{$attributes}` SET `{$column}` = REPLACE(`{$column}`, ?, ?) WHERE INSTR(`{$column}`, ?) > 0",
                    ['Rovexo\\ConfigboxCustomizations\\', 'Rovexo\\CbxCustomizations\\', 'Rovexo\\ConfigboxCustomizations\\']
                );
            }
        }

        $rules = $setup->getTable('authorization_rule');

        if ($connection->isTableExists($rules)) {
            // The table has no unique key: a role that holds a right under both names has it twice, which counts once
            $connection->query(
                "UPDATE `{$rules}` SET `resource_id` = REPLACE(`resource_id`, ?, ?) WHERE INSTR(`resource_id`, ?) = 1",
                ['Rovexo_ConfigboxCustomizations::', 'Rovexo_CbxCustomizations::', 'Rovexo_ConfigboxCustomizations::']
            );
        }
    }
}
