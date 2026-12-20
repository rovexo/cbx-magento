<?php

namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Model\EmailNotificationInterface;

/**
 * Keeps back Magento's welcome mail while the switch is on, for the time an account is made: for the people of the
 * sample data (configbox:sampledata:seed), whose addresses are made up, and for accounts made on the way
 * (Model\SilentAccount), who get ConfigBox's mail with a link that does not run out.
 */
class WithoutWelcomeMail
{
    /** @var bool */
    public static $active = false;

    /**
     * @param callable $make Makes the account
     * @return mixed What $make returns
     */
    public static function during(callable $make)
    {
        $before = self::$active;
        self::$active = true;

        try {
            return $make();
        } finally {
            self::$active = $before;
        }
    }

    /**
     * @param EmailNotificationInterface $subject
     * @param callable $proceed
     * @param mixed ...$arguments
     * @return void
     */
    public function aroundNewAccount(EmailNotificationInterface $subject, callable $proceed, ...$arguments): void
    {
        if (!self::$active) {
            $proceed(...$arguments);
        }
    }
}
