<?php
namespace Rovexo\Cbx\Model\Customer;

use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Customer\Model\Session;

/**
 * A new password ends the customer's other sessions (journey B11).
 *
 * Magento means to do that itself: AccountManagement::resetPassword() sets customer_entity.session_cutoff and its
 * CutoffValidator compares it with the visitor's start. That check depends on the visitor data being read when the
 * customer session starts, and on a shop like this one a session that signed in before the cut-off stays signed in.
 * So the module keeps its own record: the time a session signed in, which is compared with the same cut-off on every
 * storefront request. Magento's own check stays as it is; this one only adds to it.
 */
class SessionCutoff
{
    /** The session's key for the time it signed in. */
    const SIGNED_IN_AT = 'cbx_signed_in_at';

    /** @var Session */
    protected $session;

    /** @var CustomerResource */
    protected $customerResource;

    public function __construct(Session $session, CustomerResource $customerResource)
    {
        $this->session = $session;
        $this->customerResource = $customerResource;
    }

    /** Records that this session signed in now. */
    public function markSignedIn()
    {
        $this->session->setData(self::SIGNED_IN_AT, time());
    }

    /**
     * Signs this session out where it signed in before the customer's cut-off.
     *
     * @return bool true when it was signed out
     */
    public function enforce()
    {
        if (!$this->session->isLoggedIn() || !method_exists($this->customerResource, 'findSessionCutOff')) {
            return false;
        }

        $signedInAt = $this->session->getData(self::SIGNED_IN_AT);

        // A session from before this record existed starts it now.
        if (!$signedInAt) {
            $this->markSignedIn();
            return false;
        }

        $cutoff = $this->customerResource->findSessionCutOff((int) $this->session->getCustomerId());

        if ($cutoff === null || $cutoff <= (int) $signedInAt) {
            return false;
        }

        $this->session->logout();
        $this->session->regenerateId();

        return true;
    }

    /**
     * After a new password: the session that set it stays signed in, if it is that customer's.
     *
     * @param string $email The customer's address
     */
    public function keepSessionOf($email)
    {
        if ($this->session->isLoggedIn()
            && strcasecmp((string) $this->session->getCustomer()->getEmail(), (string) $email) === 0) {
            $this->markSignedIn();
        }
    }
}
