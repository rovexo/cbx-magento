<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KenedoPlatformMagento2;
use KenedoPlatformMagento2StaffSignIn;
use LogicException;
use Rovexo\CbxCore\Framework\Data\Row;
use Rovexo\CbxCore\Framework\Platform\BackOfficeSignIn;
use Rovexo\CbxCore\Framework\Platform\HostUsers;
use Rovexo\CbxCore\Framework\Platform\LegacyPlatform;

/**
 * Staff sign in on the website with their Magento admin user: its password, Magento's lock, and the second step of Magento's own
 * two-factor module (Magento_TwoFactorAuth), worked out by KenedoPlatformMagento2StaffSignIn (staffsignin.php, where the component's
 * tests reach it).
 *
 * While somebody of the staff works, the customer signed in on the same browser is nobody: MagentoHostUsers does that. A store
 * that puts a HostUsers of its own in the container extends MagentoHostUsers; any other class is refused here.
 */
class MagentoBackOfficeSignIn implements BackOfficeSignIn
{
    protected ?KenedoPlatformMagento2StaffSignIn $signIn = null;

    public function __construct(protected HostUsers $users)
    {
    }

    public function checkBackOfficePassword(string $userName, string $password): array
    {
        $answer = new Row((array) $this->getSignIn()->checkPassword($userName, $password));
        $userId = $answer->int('userId');
        $outcome = $answer->string('outcome');

        if ($outcome === self::OK && $userId > 0) {
            return ['outcome' => self::OK, 'userId' => $userId];
        }

        return ['outcome' => ($outcome === self::HOST_ONLY) ? self::HOST_ONLY : self::REFUSED, 'userId' => 0];
    }

    public function getBackOfficeSecondStep(int $userId): array
    {
        $answer = new Row((array) $this->getSignIn()->getSecondStep($userId));
        $ways = $answer->raw('ways');

        // Only a clear "no" does without the second step
        return ['needed' => $answer->raw('needed') !== false, 'ways' => \is_array($ways) ? LegacyPlatform::toStrings($ways) : []];
    }

    public function checkBackOfficeCode(int $userId, string $way, string $code): bool
    {
        return (bool) $this->getSignIn()->checkCode($userId, $way, $code);
    }

    public function getBackOfficeKeyRequest(int $userId): array
    {
        $answer = new Row((array) $this->getSignIn()->getKeyRequest($userId));

        return ['options' => $answer->string('options'), 'challenge' => $answer->string('challenge')];
    }

    public function checkBackOfficeKey(int $userId, string $answer, string $challenge): bool
    {
        return (bool) $this->getSignIn()->checkKey($userId, $answer, $challenge);
    }

    public function getBackOfficeUserMark(int $userId): string
    {
        return (string) $this->getSignIn()->getMark($userId);
    }

    public function workAsBackOfficeUser(int $userId): void
    {
        if (!$this->users instanceof MagentoHostUsers) {
            // Going on would leave the browser's customer signed in while staff work
            throw new LogicException('Staff can work on the website only with a HostUsers that extends ' . MagentoHostUsers::class . ', not ' . $this->users::class . '.');
        }

        $this->users->workAsBackOfficeUser($userId);
    }

    protected function getSignIn(): KenedoPlatformMagento2StaffSignIn
    {
        if ($this->signIn === null) {
            require_once \dirname((string) (new \ReflectionClass(KenedoPlatformMagento2::class))->getFileName()) . '/staffsignin.php';
            $this->signIn = new KenedoPlatformMagento2StaffSignIn();
        }

        return $this->signIn;
    }
}
