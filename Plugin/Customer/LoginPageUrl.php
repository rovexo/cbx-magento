<?php
namespace Rovexo\Cbx\Plugin\Customer;

use Magento\Customer\Model\Url;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\UrlInterface;
use Rovexo\Cbx\Model\LoginPage;

/**
 * Magento's own links to a login and to registration - the header's "Sign In" and "Create an Account",
 * and every other caller of Customer\Model\Url - lead to ConfigBox's sign-in page while the store's
 * "Sign-in page" setting is ConfigBox's. The way back Magento put in `referer` travels along as
 * return_success; without one, the page the link stands on.
 *
 * Registration is only redirected where ConfigBox runs it: the company account request (company
 * accounts on request). Otherwise "Create an Account" stays Magento's form.
 */
class LoginPageUrl
{
    /** @var LoginPage */
    private $loginPage;

    /** @var UrlInterface */
    private $urlBuilder;

    /** @var RequestInterface */
    private $request;

    public function __construct(LoginPage $loginPage, UrlInterface $urlBuilder, RequestInterface $request)
    {
        $this->loginPage = $loginPage;
        $this->urlBuilder = $urlBuilder;
        $this->request = $request;
    }

    /**
     * @param Url $subject
     * @param string $result
     * @return string
     */
    public function afterGetLoginUrl(Url $subject, $result)
    {
        if (!$this->loginPage->usesOwnPage()) {
            return $result;
        }

        $referer = $this->loginPage->refererOf((string) $result);
        $return = ($referer !== '') ? $this->loginPage->returnUrlFrom($referer) : $this->currentPage();

        $own = $this->loginPage->ownLoginUrl($return);
        return ($own !== '') ? $own : $result;
    }

    /**
     * @param Url $subject
     * @param string $result
     * @return string
     */
    public function afterGetRegisterUrl(Url $subject, $result)
    {
        if (!$this->loginPage->usesOwnPage()) {
            return $result;
        }
        $own = $this->loginPage->ownRegisterUrl();
        return ($own !== '') ? $own : $result;
    }

    /**
     * The page a link is printed on, as a way back - not when that is an account page a guest cannot
     * open anyway (login, create, forgot password), and not for a POST.
     *
     * @return string
     */
    private function currentPage(): string
    {
        if (!$this->request->isGet()) {
            return '';
        }
        $current = (string) $this->urlBuilder->getCurrentUrl();
        return preg_match('#/customer/account/(login|create|forgotpassword|createpassword|logout)#', $current) ? '' : $current;
    }
}
