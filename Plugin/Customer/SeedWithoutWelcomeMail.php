<?php

namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Model\EmailNotificationInterface;

/**
 * The people of the sample data get an account, but no welcome mail: their addresses are made up.
 * Switched on by configbox:sampledata:seed for the time it runs.
 */
class SeedWithoutWelcomeMail
{
    /** @var bool */
    public static $active = false;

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
