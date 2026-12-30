<?php
namespace Rovexo\Cbx\Model\Cart;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;

/**
 * Whether a cart's ConfigBox lines can be brought up to date with what ConfigBox prices now: on the storefront only,
 * where the shopper is the person the price is for, and with ConfigBox started (booting it here if Magento collects
 * the cart before anything else did). The admin's order form, cron, the REST API, GraphQL and the console collect carts
 * too, for somebody else or for nobody: there a line keeps what it stored.
 */
class LiveConfiguration
{
    /** @var State */
    protected $state;

    public function __construct(State $state)
    {
        $this->state = $state;
    }

    /**
     * @return bool
     */
    public function isAvailable()
    {
        try {
            $area = $this->state->getAreaCode();
        } catch (\Throwable $e) {
            return false;
        }

        if ($area !== Area::AREA_FRONTEND || PHP_SAPI === 'cli') {
            return false;
        }

        if (!class_exists('KenedoModel', false) || !defined('KENEDO_INIT_DONE')) {
            try {
                (new \Rovexo_Cbx_KenedoLoader())->initKenedo();
                \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            } catch (\Throwable $e) {
                return false;
            }
        }

        if (!class_exists('KenedoModel') || !class_exists('ConfigboxUserHelper')) {
            return false;
        }

        // ConfigBox's own session follows the Magento customer signed in now, whose group's prices count.
        try {
            \ConfigboxUserHelper::syncWithPlatformUser();
        } catch (\Throwable $e) {
            return false;
        }

        return true;
    }
}
