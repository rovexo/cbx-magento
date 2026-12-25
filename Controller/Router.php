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
 * action. The paths below do not fit that shape: `/cbx-api/v1/schemas/read/product.json` runs to any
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
     * The path-to-params table. Ordered: the two metadata documents first (they do not carry the
     * `/cbx-api/` segment at all), then MCP, then the versioned REST API.
     *
     * @param string $path Leading slash, no trailing slash, no store code.
     * @return array<string,string>|null
     */
    private function resolve($path)
    {
        $base = [
            'option' => 'com_configbox',
            // Every task here returns a response body rather than a page. Without this the library
            // would look for site chrome to wrap it in.
            'output_mode' => 'view_only',
        ];

        // RFC 8414 - Authorization Server Metadata. Pre-auth by design: a client reads it before it
        // holds any credential.
        if (preg_match('#^/\.well-known/oauth-authorization-server$#', $path)) {
            return $base + ['controller' => 'oauth', 'task' => 'asMetadata'];
        }

        // RFC 9728 - Protected Resource Metadata. The path is the resource's own path inserted after
        // the well-known prefix, so only THIS store's MCP endpoint is served; any other resource is
        // not ours to describe.
        if (preg_match('#^/\.well-known/oauth-protected-resource/cbx-api/mcp$#', $path)) {
            return $base + ['controller' => 'oauth', 'task' => 'prMetadata'];
        }

        // The back office is an OAuth resource of its own: administrators' own Claude apps
        // (ConfigboxAssistantApp). Its metadata where RFC 9728 puts it, and - for a client that inserts
        // the resource path after the authorization-server document too - the same server document.
        if (preg_match('#^/\.well-known/oauth-protected-resource/cbx-api/backoffice/mcp$#', $path)) {
            return $base + ['controller' => 'oauth', 'task' => 'backOfficePrMetadata'];
        }
        if (preg_match('#^/\.well-known/oauth-authorization-server/cbx-api/backoffice/mcp$#', $path)) {
            return $base + ['controller' => 'oauth', 'task' => 'asMetadata'];
        }

        // The back office's MCP endpoint, its metadata (what its 401 names) and the upload address of
        // the tool get_upload_address. Named one by one, as PunchOut's: each authenticates itself (the
        // app's bearer token, the address's secret), and no other back-office task may ride the CSRF
        // exemption of the API action. Matched before the generic MCP and v1 branches.
        if (preg_match('#^/cbx-api/backoffice/(mcp|metadata|upload)$#', $path, $m)) {
            return $base + ['controller' => 'backoffice', 'task' => $m[1]];
        }

        // The MCP endpoint is a SIBLING of the versioned API, not a child: it carries no URL version
        // because MCP versions itself in-band, and because this exact URL is every issued token's
        // audience. Matched before the v1 branch so nothing under /cbx-api/v1/ can reach it.
        if (preg_match('#^/cbx-api/mcp$#', $path)) {
            return $base + ['controller' => 'apiv1', 'task' => 'mcp'];
        }

        // Google's way back after the sign-in on the screen "Google set-up" (ConfigboxGoogleSetup::getRedirectUri()). Public:
        // the one-time state, bound to a cookie of the browser that started, lets only that browser in.
        if ($path === '/cbx-api/googlesetup/callback') {
            return $base + ['controller' => 'googlesetup', 'task' => 'callback'];
        }

        // A configuration's short link (ConfigboxConfigurationLinks::getShortUrl(), controller c): leads to the product page
        // with the code after the #. Without it the link would be the endpoint address, with the visitor's form key in it.
        if (preg_match('#^/cbx-api/c/([A-Za-z0-9]{1,32})$#', $path, $m)) {
            return $base + ['controller' => 'c', 'task' => strtolower($m[1])];
        }

        // The OAuth authorization-server endpoints: authorize, login, consent, token, register.
        if (preg_match('#^/cbx-api/oauth/([A-Za-z0-9_]+)$#', $path, $m)) {
            return $base + ['controller' => 'oauth', 'task' => $m[1]];
        }

        // PunchOut: a purchasing system's entries (it authenticates itself with the account's
        // credentials) and the two browser steps. Named one by one: routing any task here would hand it
        // the CSRF exemption of the API action. returnCart only ever answers the session's own cart to
        // the address that session was opened with.
        if (preg_match('#^/cbx-api/punchout/(oci|secureOci|cxml|order|start|returnCart)$#', $path, $m)) {
            return $base + ['controller' => 'punchout', 'task' => $m[1]];
        }

        // The agent commerce protocols: the two discovery documents, and the resource paths
        // (checkout_sessions/{id}/complete, feed.jsonl, orders/{id}) handed over whole to ONE task each.
        // A bearer token authenticates them; the controller answers 404 while the store has them off.
        if (preg_match('#^/\.well-known/(acp|ucp)(?:\.json)?$#', $path, $m)) {
            return $base + ['controller' => 'agentcommerce', 'task' => $m[1] === 'ucp' ? 'ucpProfile' : 'acpDiscovery'];
        }
        if (preg_match('#^/cbx-api/(acp|ucp)(?:/(.*))?$#', $path, $m)) {
            return $base + ['controller' => 'agentcommerce', 'task' => $m[1], 'cb_api_path' => $m[2] ?? ''];
        }

        // The REST resource API. Everything after v1/ rides in cb_api_path - the controller's own
        // PATH_VAR - and its route() decides the rest from that plus the HTTP method. The name is a
        // cross-repo contract: send something the controller does not read and getPath() comes back
        // empty, so every call quietly answers the store index with a 200 instead of failing.
        if (preg_match('#^/cbx-api/v1(?:/(.*))?$#', $path, $m)) {
            return $base + [
                'controller' => 'apiv1',
                'task' => 'dispatch',
                'cb_api_path' => isset($m[1]) ? $m[1] : '',
            ];
        }

        return null;
    }
}
