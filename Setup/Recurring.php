<?php

namespace Rovexo\Cbx\Setup;

use Magento\Framework\Setup\InstallSchemaInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Filesystem\Driver\File;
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

    /**
     * Recurring constructor.
     *
     * @param DirectoryList $directoryList DirectoryList object
     * @param File $file
     * @param State $state
     */
    public function __construct(
        DirectoryList $directoryList,
        File $file,
        State $state
    ) {
        $this->_directoryList = $directoryList;
        $this->_file = $file;
        $this->_state = $state;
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
        // setup:upgrade runs without an area, and ConfigBox asks for one while it migrates (its settings,
        // the platform's isAdminArea()): "Area code is not set" left the stored settings unread and a
        // migration skipping a model. Migrations are back-office work, so they run as adminhtml - emulated,
        // so the area is unset again for whatever setup:upgrade runs next. When an area is set already
        // (a caller that set one itself), it is left as it is.
        try {
            $hasArea = (string) $this->_state->getAreaCode() !== '';
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $hasArea = false;
        }

        if ($hasArea) {
            $this->_applyCbUpgrades($setup);
            return;
        }

        $this->_state->emulateAreaCode(Area::AREA_ADMINHTML, function () use ($setup) {
            $this->_applyCbUpgrades($setup);
        });
    }

    /**
     * Trigger's CB's upgrade process (using M2's setup connection)
     * @param SchemaSetupInterface $setup SchemaSetup object
     */
    protected function _applyCbUpgrades($setup)
    {

        $connection = $setup->getConnection();

        // Init Kenedo (which leads to CB's upgrade helper running and setting up the tables)
        $kenedo = new KenedoLoader();
        $kenedo->initKenedo();
        $kenedo->changeDbConnection($connection);
        $kenedo->applyUpdates();
    }
}
