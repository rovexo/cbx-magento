<?php
namespace Rovexo\Cbx\Plugin\Checkout;

use Magento\Checkout\Block\Registration;
use Magento\Checkout\Model\Session;

/**
 * The success page offers a guest "Create an Account". Where the order has made one already
 * (Model\SilentAccount), that button could only end in an error.
 */
class RegistrationAfterSilentAccount
{
    /** @var Session */
    protected $checkoutSession;

    public function __construct(Session $checkoutSession)
    {
        $this->checkoutSession = $checkoutSession;
    }

    /**
     * @param Registration $subject
     * @param callable $proceed
     * @return string
     */
    public function aroundToHtml(Registration $subject, callable $proceed)
    {
        return $this->checkoutSession->getLastRealOrder()->getCustomerId() ? '' : $proceed();
    }
}
