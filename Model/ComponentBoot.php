<?php
namespace Rovexo\Cbx\Model;

use Psr\Log\LoggerInterface;
use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Boots ConfigBox where no controller did: REST, GraphQL, cron, the command line. Never fatal.
 */
class ComponentBoot
{
    /** @var LoggerInterface */
    private $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param string $what What ConfigBox is needed for and what happens without it - for the log
     * @return bool Whether ConfigBox is there
     */
    public function ensure(string $what): bool
    {
        if (class_exists('KenedoPlatformMagento2', false) && defined('KENEDO_INIT_DONE')) {
            // Booted by another way: the module's observers too (once per request)
            \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            return true;
        }

        try {
            (new KenedoLoader())->initKenedo();
            \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            return class_exists('ConfigboxCommerce2Partner');
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox could not boot for ' . $what . ': ' . $e->getMessage());
            return false;
        }
    }
}
