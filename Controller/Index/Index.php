<?php
/** @noinspection DuplicatedCode */

namespace Rovexo\Cbx\Controller\Index;

use Exception;
use KenedoController;
use KenedoObserver;
use KenedoPlatform;
use KRequest;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;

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

        // ConfigBox's own order id, not one of Magento's: what the page around the view is made of would look
        // it up there (PayPal_Braintree's StoreConfigResolver, through the mini cart) and the page would end
        // in a 500. getParams() merges the path, the query string and the post, so it has to leave all three;
        // ConfigBox has its copy in KRequest by now.
        if (isset($params['order_id'])) {
            $request = $this->getRequest();
            $request->setParam('order_id', null);
            $request->getQuery()->offsetUnset('order_id');
            $request->getPost()->offsetUnset('order_id');
        }

        // No default controller. This was 'admindashboard' whenever `controller` was empty - also when a
        // `view` was asked for, so every storefront page addressed by view (the invitation page, the
        // partner area) ran the back-office dashboard and died on its authorisation check with a 500.
        // A request naming neither has nothing to show and gets an empty page.

        $outputMode = KenedoPlatform::p()->getOutputMode();

        if ($outputMode == 'view_only' || $outputMode == 'in_html_doc') {
            KenedoPlatform::p()->echoOutput($this->getOutput());
        } else {
            // A ConfigBox page inside the store's own page: header, navigation, footer, the theme.
            // The view runs FIRST - a task that redirects leaves before any layout is built, and the
            // stylesheets and scripts it registers are known when configbox.assets renders them.
            // layout/configbox_index_index.xml holds the block; it is not cacheable, which keeps the
            // whole page out of the full page cache (a one-time token page, a signed-in area).
            $output = $this->getOutput();
            // Magento sends the page with the status of its own response, which is 200 unless told otherwise:
            // a page ConfigBox says is gone (410) or not there (404) has to be passed on.
            $status = (int) http_response_code();
            if ($status >= 400) {
                $this->getResponse()->setHttpResponseCode($status);
            }
            // Every ConfigBox form posts the form key in its action address: a visitor's first page has to set the cookie.
            \Magento\Framework\App\ObjectManager::getInstance()->get(\Rovexo\Cbx\Model\FormKeyCookie::class)->share();
            $this->_view->loadLayout();
            $block = $this->_view->getLayout()->getBlock('configbox.view');
            if ($block) {
                $block->setText($output);
            }
            $title = trim((string) KenedoPlatform::p()->getDocumentTitle());
            // A page with a heading of its own shows no second one: Magento's (page.main.title, which prints
            // whatever title is set) goes. Where the view named no document title, its heading is the title.
            if (preg_match('#<h1\b[^>]*>(.*?)</h1>#is', (string) $output, $heading)) {
                $this->_view->getLayout()->unsetElement('page.main.title');
                if ($title === '') {
                    $title = trim(html_entity_decode(strip_tags($heading[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
            }
            if ($title !== '') {
                $this->_view->getPage()->getConfig()->getTitle()->set($title);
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
        // Figure out which task of which controller to execute from request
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
            // An unknown controller or view is a 404, as the shared dispatcher (configbox.php) answers on
            // the other platforms - not an exception that Magento turns into a 500 and an error report
            // for every scanner probing ?controller=... (and since 4.0.2 the test-automation controller
            // is absent from release packages). Magento answers NotFoundException with its noroute page.
            if (!KenedoController::controllerExists($className)) {
                throw new \Magento\Framework\Exception\NotFoundException(__('Page not found.'));
            }
            $controller = KenedoController::getController($className);

            // Start a new output buffer
            ob_start();

            // Execute the task. A view or task that answers "not here" throws code 404 (the dealer locator
            // while it is switched off, a record that does not exist): Magento's noroute page, as the shared
            // dispatcher answers on the other platforms - not a 500 and an error report.
            try {
                $controller->execute($task);
            } catch (\Exception $e) {
                ob_end_clean();
                // "Task not found." stays ConfigBox's own answer (the shared dispatcher treats it apart too).
                $status = (int) $e->getCode();
                // A call (view_only: every XHR and /cbx-api/) gets any refusal as problem+json with its status, as the
                // shared dispatcher answers on the other platforms (an unknown task, a record that is not there).
                if ($status >= 400 && $status < 500 && KenedoPlatform::p()->getOutputMode() === 'view_only') {
                    return $this->refusal($status, $e->getMessage());
                }
                if ($status === 404 && strpos($e->getMessage(), 'Task not found.') !== 0) {
                    throw new \Magento\Framework\Exception\NotFoundException(__('Page not found.'), $e);
                }
                // A task the visitor may not run (abortUnauthorized(): an admin controller's form, store or
                // delete) is a refusal, not a fault: 401/403 - not a 500 and an error report with the stack trace.
                if ($status === 401 || $status === 403) {
                    return $this->refusal($status, $e->getMessage());
                }
                throw $e;
            }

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

    /**
     * The answer to a task that refused: problem+json for a call, a short note in the page otherwise (401, 403).
     *
     * @param int $status 4xx
     * @param string $message ConfigBox's own words (the log identifier of abortUnauthorized())
     * @return string
     */
    protected function refusal($status, $message)
    {
        KenedoPlatform::p()->setResponseStatus($status);

        if (KenedoPlatform::p()->getOutputMode() === 'view_only') {
            KenedoPlatform::p()->setDocumentMimeType('application/problem+json');
            $codes = array(400 => 'BAD_REQUEST', 401 => 'AUTHENTICATION_REQUIRED', 403 => 'NOT_PERMITTED', 404 => 'NOT_FOUND', 409 => 'CONFLICT', 422 => 'VALIDATION_FAILED');
            return \ConfigboxApiResponse::problem($status, isset($codes[$status]) ? $codes[$status] : 'BAD_REQUEST', $message)->toJson();
        }

        return '<div class="kenedo-view cb-not-permitted"><p>'
            . htmlspecialchars(\KText::_('NOT_PERMITTED_PAGE', 'You may not open this page.'), ENT_QUOTES, 'UTF-8')
            . '</p></div>';
    }
}
