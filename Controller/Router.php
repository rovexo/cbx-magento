<?php

namespace Rovexo\Cbx\Controller;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;

/**
 * Routes ConfigBox's API paths, which Magento's standard router cannot reach.
 *
 * The standard router resolves exactly three segments after the frontName to a controller class and
 * action. These paths do not fit that shape: `/cbx-api/v1/schemas/read/product.json` runs to any
 * depth and carries dots, and the RFC-mandated metadata documents live at the site root under
 * `/.well-known/`, which is not a frontName anybody may register. So the module registers this
 * router in RouterList instead and translates the path into the request params the library
 * dispatches on - the same translation Joomla does in its system plugin and WordPress does in
 * configbox_cb_api_inject_params(). One contract, three hosts.
 *
 * WHY THESE URLS ARE FIXED STRINGS AND NOT SOMETHING CONFIGURABLE. `/cbx-api/mcp` is the OAuth
 * protected-resource identifier recorded as the `audience` of every token this store issues, and
 * `/.well-known/oauth-protected-resource/cbx-api/mcp` is where RFC 9728 says a client will look for
 * it. The library builds both from ConfigboxOauthHelper, hardcoded, on every platform. A URL that
 * differed per host would invalidate tokens and break discovery; this router exists to make
 * Magento serve the addresses the library already advertises, not to choose new ones.
 *
 * WHAT IS DELIBERATELY NOT ROUTED: the generic `/cbx-api/<controller>/<task>` XHR form that Joomla
 * and WordPress also accept. On those hosts it is the storefront's ordinary AJAX endpoint; here the
 * storefront keeps using `configbox/index/index` with a form key, because routing arbitrary
 * controller tasks into the CSRF-exempt API action would hand every session-authenticated task a
 * CSRF hole. KenedoPlatformMagento2::getEndpointUrl() is unchanged for the same reason.
 */
class Router implements RouterInterface
{
    /** @var ActionFactory */
    private $actionFactory;

    /**
     * @param ActionFactory $actionFactory
     */
    public function __construct(ActionFactory $actionFactory)
    {
        $this->actionFactory = $actionFactory;
    }

    /**
     * @param RequestInterface $request
     * @return ActionInterface|null Null hands the request to the next router, so an unmatched path
     *                              still reaches Magento's own 404 rather than being swallowed here.
     */
    public function match(RequestInterface $request)
    {
        // getPathInfo(), not getRequestUri(): Magento has already stripped the store code by the time
        // a router runs (web/url/use_store is on here), so this matches whether or not the caller
        // included one. It is also why the canonical URLs carry no store code - they are built from
        // getUrlBase(), which is URL_TYPE_WEB.
        $path = '/' . trim((string) $request->getPathInfo(), '/');

        $params = $this->resolve($path);

        if ($params === null) {
            return null;
        }

        $request->setModuleName('configbox')->setControllerName('api')->setActionName('index');

        foreach ($params as $key => $value) {
            $request->setParam($key, $value);
        }

        return $this->actionFactory->create(\Magento\Framework\App\Action\Forward::class);
    }

    /**
     * What the path means, in CBX's words: the component's EndpointAddresses knows the addresses of every platform. Of
     * the generic /cbx-api/<controller>/<task> form it gives only the tasks called from outside (readCalledFromOutside),
     * because the API action takes no form key; any other one is null and goes on to the next router.
     *
     * @param string $path Leading slash, no trailing slash, no store code.
     * @return array<string,string>|null
     */
    private function resolve($path)
    {
        $words = explode('/', trim($path, '/'));

        // Cheap first: CBX starts only for a path that can be one of its own
        if (!in_array($words[0], ['cbx-api', '.well-known', 'llms.txt', 'llms'], true)) {
            return null;
        }

        if (!class_exists('KenedoPlatformMagento2', false) || !defined('KENEDO_INIT_DONE')) {
            (new \Rovexo_Cbx_KenedoLoader())->initKenedo();
            \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
        }

        return (new \Rovexo\CbxCore\Framework\Http\EndpointAddresses())->readCalledFromOutside($path);
    }
}
