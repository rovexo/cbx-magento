<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Controller\Ajax\Login;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Response\RedirectInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Rovexo\Cbx\Model\LoginPage;

/**
 * Magento's sign-in inside the checkout (and its popup) refused a right password, because the account signs in with a
 * second step (SecondSignInStep sets the flag; reading it clears it). Magento's form cannot ask for that step:
 * ConfigBox's sign-in page does, says why, and comes back to the page the customer was on. Everybody else signs in in place.
 */
class SecondStepFromCheckout
{
    /** @var LoginPage */
    protected $loginPage;
    /** @var CustomerSession */
    protected $customerSession;
    /** @var RedirectInterface */
    protected $redirect;
    /** @var JsonFactory */
    protected $jsonFactory;

    public function __construct(
        LoginPage $loginPage,
        CustomerSession $customerSession,
        RedirectInterface $redirect,
        JsonFactory $jsonFactory
    ) {
        $this->loginPage = $loginPage;
        $this->customerSession = $customerSession;
        $this->redirect = $redirect;
        $this->jsonFactory = $jsonFactory;
    }

    /**
     * @param Login $subject
     * @param \Magento\Framework\Controller\ResultInterface $result
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function afterExecute(Login $subject, $result)
    {
        if (!$this->customerSession->getData(SecondSignInStep::SESSION_KEY, true)) {
            return $result;
        }

        $url = $this->loginPage->ownLoginUrl((string) $this->redirect->getRefererUrl());

        if ($url === '') {
            return $result;
        }

        // The page the browser goes to says why
        $this->customerSession->setData(SecondStepSentence::SESSION_KEY, true);

        // Magento's script follows redirectUrl only in an answer without errors
        return $this->jsonFactory->create()->setData(['errors' => false, 'message' => '', 'redirectUrl' => $url]);
    }
}
