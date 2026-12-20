<?php
/** @noinspection DuplicatedCode */

namespace Rovexo\Cbx\Controller\Adminhtml\Admin;

use Exception;
use KRequest;
use Magento\Backend\App\Action;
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
     * (KenedoPlatformMagento2::getBackOfficeUrl(): a new account request, an agent order to approve).
     *
     * Magento's admin URLs carry a key per admin session, which a mail cannot know; Magento sends a
     * request without a valid key to the start page. Here a signed-in admin's key-less GET that only
     * DISPLAYS a screen (no task, or task=display) is redirected to the same screen with their own key,
     * so the check then passes as usual. Everything else - a task, a POST, an XHR - goes through
     * Magento's own check unchanged; a GET that would change something still needs the key.
     *
     * @return bool
     */
    public function _processUrlKeys()
    {
        $request = $this->getRequest();
        $displayOnly = in_array((string)$request->getParam('task', ''), ['', 'display'], true);
        $isXhr = $request->getQuery('isAjax', false) || $request->getQuery('ajax', false)
            || (string)$request->getParam('output_mode', '') === 'view_only';

        if ($this->_auth->isLoggedIn() && !$request->isPost() && $displayOnly && !$isXhr
            && $this->_backendUrl->useSecretKey() && !$this->_validateSecretKey()) {
            $params = $request->getParams();
            unset($params['key'], $params['form_key']);
            $this->_actionFlag->set('', self::FLAG_NO_DISPATCH, true);
            $this->_actionFlag->set('', self::FLAG_NO_POST_DISPATCH, true);
            $this->_redirect('configbox/admin/index', $params);
            return false;
        }

        return parent::_processUrlKeys();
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
