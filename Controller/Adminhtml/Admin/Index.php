<?php
/** @noinspection DuplicatedCode */

namespace Rovexo\Cbx\Controller\Adminhtml\Admin;

use Exception;
use KRequest;
use Magento\Backend\App\Action;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use KenedoController;
use KenedoObserver;
use KenedoPlatform;

/**
 * Class Index
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class Index extends Action
{

    /**
     * Opens a ConfigBox screen from a link that has no secret key - the links in ConfigBox's mails
     * (KenedoPlatformMagento2::getBackOfficeUrl(): a new account request, an agent order to approve), the consent page
     * an administrator's own Claude app opens, and the way into the product builder.
     *
     * Magento's admin URLs carry a key per admin session, which a mail cannot know; Magento sends a
     * request without a valid key to the start page. Here a signed-in admin's key-less GET that only
     * DISPLAYS a screen (see isKeylessDisplay()) is redirected to the same screen with their own key,
     * so the check then passes as usual. Everything else - a task, a POST, an XHR - goes through
     * Magento's own check unchanged; a GET that would change something still needs the key.
     *
     * @return bool
     */
    public function _processUrlKeys()
    {
        $request = $this->getRequest();

        if ($this->_auth->isLoggedIn() && !$request->isPost() && $this->isKeylessDisplay()
            && $this->_backendUrl->useSecretKey() && !$this->_validateSecretKey()) {
            $this->redirectToOwnKey();
            return false;
        }

        return parent::_processUrlKeys();
    }

    /**
     * Back to the address asked for after Magento's sign-in. The sign-in form posts to the address it was shown at;
     * with secret keys on, Magento's Authentication plugin then sends everybody to the start page, because the key in
     * that address cannot be trusted. For a key-less display link that is the wrong place: the person came for that
     * screen (a mail's record, the consent page of their own Claude app). So here, after a sign-in that worked, such
     * a link goes to the same screen with the new session's key - as a signed-in admin's would in _processUrlKeys().
     *
     * @param RequestInterface $request
     * @return ResponseInterface
     */
    public function dispatch(RequestInterface $request)
    {
        // The sign-in has just happened in Magento's Authentication plugin, which empties the form's `login` field
        if ($request->isPost() && array_key_exists('login', (array)$request->getPostValue()) && $this->_auth->isLoggedIn()
            && $this->isKeylessDisplay() && $this->_backendUrl->useSecretKey() && !$this->_validateSecretKey()) {
            $this->redirectToOwnKey();
            return $this->_response;
        }

        return parent::dispatch($request);
    }

    /**
     * Whether this request only DISPLAYS a screen, so that a link without a key may lead there: no task, task=display,
     * task=edit of an existing record (a mail names the quote to price), or the way into the product builder
     * (adminbuilderassistant, task openBuilder - it only opens the builder for whoever is signed in, like the button).
     *
     * A screen loaded into the page (output_mode=view_only) counts too: the tab that follows an administrator's own
     * Claude app loads the key-less addresses the app's tools make (they are made outside the admin area, see
     * ConfigboxAdminAssistantHelper::getScreenUrl()), and the browser follows the redirect with the key on its own.
     * Magento's own XHRs (isAjax, ajax) are not ConfigBox screens and keep Magento's answer.
     *
     * @return bool
     */
    protected function isKeylessDisplay()
    {
        $request = $this->getRequest();
        $task = (string)$request->getParam('task', '');
        $displayOnly = in_array($task, ['', 'display'], true)
            || ($task === 'edit' && (int)$request->getParam('id', 0) > 0)
            || ($task === 'openBuilder' && (string)$request->getParam('controller', '') === 'adminbuilderassistant');
        $isMagentoXhr = $request->getQuery('isAjax', false) || $request->getQuery('ajax', false);

        return $displayOnly && !$isMagentoXhr;
    }

    /**
     * The same screen again, with this session's key: the link's own parameters, without the sign-in form's.
     *
     * @return void
     */
    protected function redirectToOwnKey()
    {
        $params = $this->getRequest()->getParams();
        unset($params['key'], $params['form_key'], $params['login']);
        $this->_actionFlag->set('', self::FLAG_NO_DISPATCH, true);
        $this->_actionFlag->set('', self::FLAG_NO_POST_DISPATCH, true);
        $this->_redirect('configbox/admin/index', $params);
    }

    /**
     * The main execute() method
     *
     * @return ResponseInterface|ResultInterface|void
     */
    public function execute()
    {
        // Set all GET/POST parameters again - ungodly stuff, but hey!
        $params = $this->getRequest()->getParams();
        foreach ($params as $key => $value) {
            KRequest::setVar($key, $value);
        }

        // Set a default controller in case no controller or view is requested
        if (KRequest::getVar('controller') == '') {
            KRequest::setVar('controller', 'admindashboard');
        }

        $outputMode = KenedoPlatform::p()->getOutputMode();

        if ($outputMode == 'view_only' || $outputMode == 'in_html_doc') {
            KenedoPlatform::p()->echoOutput($this->getOutput());
        } else {
            $this->_view->loadLayout();
            // Magento's own header row and the browser tab name the screen ("Quotes", "Settings"): the
            // block takes the title out of ConfigBox's view (it renders while the layout loads). Where the
            // view has none, "CBX", as the menu entry. The sidebar marks the CBX entry as the current one.
            $this->_setActiveMenu('Rovexo_Cbx::configbox');
            $title = $this->_view->getPage()->getConfig()->getTitle();
            $title->prepend(__('CBX'));
            $block = $this->_view->getLayout()->getBlock('configboxadmin');
            $screenTitle = $block ? $block->takeScreenTitle() : '';
            if ($screenTitle !== '') {
                $title->prepend($screenTitle);
            }
            $this->_view->renderLayout();
        }
    }

    /**
     * Get output from CB library
     *
     * @return false|string
     * @throws Exception
     */
    protected function getOutput()
    {
        // Figure out which task of which controller to execute from the request
        $component = KRequest::getKeyword('option', 'com_configbox');
        $controllerName = KRequest::getKeyword('controller', '');
        $viewName = KRequest::getKeyword('view', '');
        $task = KRequest::getKeyword('task', 'display');

        $output = "";

        if ($controllerName || $viewName) {
            $className = KenedoController::getControllerClass(
                $component,
                $controllerName,
                $viewName
            );
            $controller = KenedoController::getController($className);

            // Start a new output buffer
            ob_start();

            // Execute the task
            $controller->execute($task);

            // Get the output so far in a variable
            $output = ob_get_clean();

            // Redirect if a task handler has set a redirectUrl
            if ($controller->redirectUrl) {
                $controller->redirect();
            } else {
                // Send output through observers
                KenedoObserver::triggerEvent('onBeforeRender', [&$output]);

                // Render the output
                $output = KenedoPlatform::p()->getRenderedOutput($output);

                // Restore error handler to give the platform a normal environment
                KenedoPlatform::p()->restoreErrorHandler();
                KenedoPlatform::p()->restoreExceptionHandler();

            }
        }

        return $output;
    }
}
