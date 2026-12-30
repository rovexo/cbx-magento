<?php

namespace Rovexo\Cbx\Controller\Api;

use Rovexo\Cbx\Host\MagentoDelivery;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Framework\Http\Request;
use Rovexo\CbxCore\Framework\Http\ResponseDelivery;
use Rovexo\CbxCore\Framework\Kernel;
use Exception;
use KenedoPlatform;
use KRequest;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\HttpDeleteActionInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPatchActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Action\HttpPutActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;

/**
 * The HTTP edge of the ConfigBox API surfaces: the REST resource API, the MCP endpoint and the
 * OAuth authorization-server endpoints. Reached only through
 * {@see \Rovexo\Cbx\Controller\Router}, which is what turns the `/cbx-api/…` and
 * `/.well-known/…` paths into the controller/task params the library dispatches on.
 *
 * DELIBERATELY SEPARATE FROM Controller/Index/Index, WHICH IT OTHERWISE DUPLICATES. That one is the
 * storefront dispatcher: its callers are the configurator's XHRs, authenticated by the Magento
 * SESSION COOKIE, so Magento's form-key guard is load-bearing there and must stay. This one serves
 * requests authenticated by a BEARER TOKEN (or, for the OAuth and metadata endpoints, by nothing at
 * all - they are what a client talks to before it holds a token), and CSRF is not a threat any of
 * them face: an attacker's page cannot make a browser attach a bearer token it does not have, and
 * an MCP client has no way to obtain a Magento form key. Exempting only this controller is what
 * lets the API work without weakening the storefront.
 *
 * The OAuth browser endpoints ride here too, and they are not unguarded: authorize/login/consent
 * carry a per-request `nonce` that ConfigboxControllerOauth compares with hash_equals(), which is
 * the same defence a form key would provide and one the library owns on every platform.
 *
 * EVERY HTTP VERB IS DECLARED, and that is not decoration. Magento 2.4 dispatches on these marker
 * interfaces: an action implementing only HttpGetActionInterface answers 404 to a POST even when
 * the route resolved perfectly. The REST API uses POST, PATCH and DELETE, and MCP is POST-only, so
 * a missing interface here would look exactly like a routing bug.
 */
class Index extends Action implements
    CsrfAwareActionInterface,
    HttpGetActionInterface,
    HttpPostActionInterface,
    HttpPutActionInterface,
    HttpPatchActionInterface,
    HttpDeleteActionInterface
{

    /**
     * @return ResponseInterface|ResultInterface|void
     * @throws Exception
     */
    public function execute()
    {
        // Hand the request over to the library the same way the storefront dispatcher does: KRequest
        // is what every Kenedo controller reads, and the router has already put 'controller', 'task'
        // and (for the REST API) 'cb_api_path' into the Magento request.
        foreach ($this->getRequest()->getParams() as $key => $value) {
            KRequest::setVar($key, $value);
        }

        // No default controller here, unlike the storefront dispatcher. Reaching this action without
        // one means the router matched and then failed to say what it matched, which is a bug to see
        // rather than to paper over with a dashboard.
        KenedoPlatform::p()->echoOutput($this->getOutput());
    }

    /**
     * Runs the requested task through CBX's kernel and has the delivery send the answer, which ends the process: JSON,
     * problem+json (the kernel's answer to a failed call, an unknown controller's 404 among them), JSON-RPC, the documents at the
     * root, or the small self-contained consent page. No layout: everything served here is a body a machine parses, or a page of
     * its own. The OAuth endpoints redirect (303 through the host login and back).
     *
     * @return string
     * @throws Exception
     */
    protected function getOutput()
    {
        if (KRequest::getKeyword('controller', '') === '') {
            return '';
        }

        Cbx::get(ResponseDelivery::class)->deliver(Cbx::get(Kernel::class)->handle(Cbx::get(Request::class)));

        return '';
    }

    /**
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
