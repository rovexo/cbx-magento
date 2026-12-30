<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KenedoPlatformMagento2;
use KLog;
use Magento\Customer\Api\SessionCleanerInterface;
use Magento\Framework\App\ObjectManager;
use Rovexo\CbxCore\Framework\Platform\Standalone\StoredAccountSecurity;
use Throwable;

/**
 * Second sign-in step and passkeys of storefront customers, in CBX's own factor store (#__cbx_signin_factors; the platform user id
 * is the customer entity id). Magento's own two-factor module guards admin users and stays in charge of them.
 *
 * On only while Magento's own sign-in is guarded: the module's Plugin\Customer\SecondSignInStep, which the loader
 * (Rovexo_Cbx_KenedoLoader) finds and records in KenedoPlatformMagento2::$signInGuardInstalled. Without it a customer who set up a
 * second step could still sign in on Magento's login with the password alone.
 *
 * @see docs/technical/com_configbox_account_security.md, "Wiring on Magento 2"
 */
class MagentoAccountSecurity extends StoredAccountSecurity
{
    protected function isOn(): bool
    {
        return \class_exists(KenedoPlatformMagento2::class, false) && KenedoPlatformMagento2::$signInGuardInstalled;
    }

    /**
     * Every session of the customer, on every device (Magento\Customer\Model\Session\SessionCleaner: the sessions Magento keeps of
     * the customer, and the customer's tokens of the APIs).
     */
    public function endAllSessions(int $platformUserId): void
    {
        try {
            ObjectManager::getInstance()->get(SessionCleanerInterface::class)->clearFor($platformUserId);
        } catch (Throwable $e) {
            KLog::log('Magento could not end the sessions of customer ' . $platformUserId . ': ' . $e->getMessage(), 'error');
        }
    }
}
