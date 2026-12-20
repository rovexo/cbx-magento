<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Message\ManagerInterface;
use Rovexo\Cbx\Controller\Index\Index;

/**
 * Says on ConfigBox's sign-in page why a customer who signed in inside the checkout was sent there
 * (SecondStepFromCheckout). The sentence becomes a message of Magento's only now: left as one at the sign-in, it
 * could be used up by the customer data the checkout loads before the browser has gone.
 */
class SecondStepSentence
{
    /** The customer session key: the sentence waits for the sign-in page */
    public const SESSION_KEY = 'cbx_second_signin_sentence';

    /** @var CustomerSession */
    protected $customerSession;
    /** @var ManagerInterface */
    protected $messages;

    public function __construct(CustomerSession $customerSession, ManagerInterface $messages)
    {
        $this->customerSession = $customerSession;
        $this->messages = $messages;
    }

    /**
     * @param Index $subject
     * @return void
     */
    public function beforeExecute(Index $subject)
    {
        $request = $subject->getRequest();

        if ($request->getParam('view') === 'user' && $request->getParam('layout') === 'login'
            && $this->customerSession->getData(self::SESSION_KEY, true)) {
            $this->messages->addErrorMessage((string) __(SecondSignInStep::REFUSAL));
        }
    }
}
