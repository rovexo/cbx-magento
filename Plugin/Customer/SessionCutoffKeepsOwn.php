<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Api\AccountManagementInterface;
use Rovexo\Cbx\Model\Customer\SessionCutoff;

/** A new password ends the other sessions, not the one that set it (Model\Customer\SessionCutoff). */
class SessionCutoffKeepsOwn
{
    /** @var SessionCutoff */
    protected $cutoff;

    public function __construct(SessionCutoff $cutoff)
    {
        $this->cutoff = $cutoff;
    }

    /**
     * @param AccountManagementInterface $subject
     * @param bool $result
     * @param string $email
     * @return bool
     */
    public function afterResetPassword(AccountManagementInterface $subject, $result, $email)
    {
        if ($result) {
            $this->cutoff->keepSessionOf($email);
        }
        return $result;
    }

    /**
     * Changing it with the old one ends the other sessions in Magento as well.
     *
     * @param AccountManagementInterface $subject
     * @param bool $result
     * @param string $email
     * @return bool
     */
    public function afterChangePassword(AccountManagementInterface $subject, $result, $email)
    {
        if ($result) {
            $this->cutoff->keepSessionOf($email);
        }
        return $result;
    }
}
