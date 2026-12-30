<?php
/** @noinspection DuplicatedCode */

namespace Rovexo\Cbx\Controller\Index;

use Exception;
use KenedoPlatform;
use KRequest;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Rovexo\Cbx\Host\MagentoDelivery;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Framework\Http\CapturedResponse;
use Rovexo\CbxCore\Framework\Http\FileResponse;
use Rovexo\CbxCore\Framework\Http\RedirectResponse;
use Rovexo\CbxCore\Framework\Http\Request;
use Rovexo\CbxCore\Framework\Http\ResponseDelivery;
use Rovexo\CbxCore\Framework\Kernel;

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
            // The delivery sends the answer and ends the process; a refusal comes back as text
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
            $title = trim((string) \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Framework\Platform\Document::class)->getDocumentTitle());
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
            // A page ConfigBox keeps out of every cache (no-store: the staff sign-in, Approvals, a one-time token
            // page) is nothing for a search engine either: Magento's head would say INDEX,FOLLOW, the store's default
            if ($this->isNoStore()) {
                $this->_view->getPage()->getConfig()->setRobots('NOINDEX,NOFOLLOW');
            }
            $this->_view->renderLayout();
        }
    }

    /**
     * @return bool Whether ConfigBox sent Cache-Control: no-store for this page
     */
    protected function isNoStore()
    {
        foreach (headers_list() as $header) {
            if (stripos($header, 'cache-control:') === 0 && stripos($header, 'no-store') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs the task the request names through CBX's kernel. An answer that leaves on its own (a redirect, a file, an XHR's answer, a
     * public document) is sent by the delivery, which ends the process; a page comes back as the body for Magento's layout.
     *
     * @return string
     * @throws Exception
     */
    protected function getOutput()
    {
        try {
            $response = Cbx::get(Kernel::class)->handle(Cbx::get(Request::class));
        } catch (\Exception $e) {
            // What the kernel throws on is a page's failure (a call, view_only, gets its answer as problem+json from the kernel)
            $status = (int) $e->getCode();
            // A view or task that answers "not here" (the dealer locator while it is switched off, a record that does not exist, a
            // controller or view a visitor typed): Magento's noroute page, not a 500 and an error report. "Task not found." stays
            // ConfigBox's own answer.
            if ($status === 404 && strpos($e->getMessage(), 'Task not found.') !== 0) {
                throw new \Magento\Framework\Exception\NotFoundException(__('Page not found.'), $e);
            }
            // A task the visitor may not run (abortUnauthorized(): an admin controller's form, store or delete) is a refusal, not a
            // fault: 401/403 - not a 500 and an error report with the stack trace.
            if ($status === 401 || $status === 403) {
                return $this->refusal($status, $e->getMessage());
            }
            throw $e;
        }

        $delivery = Cbx::get(ResponseDelivery::class);

        if (!$delivery instanceof MagentoDelivery || KenedoPlatform::p()->getOutputMode() !== Request::OUTPUT_PAGE
            || $response instanceof RedirectResponse || $response instanceof FileResponse
            || ($response instanceof CapturedResponse && $response->isComplete())) {
            $delivery->deliver($response);

            return '';
        }

        return $delivery->takePage($response);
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
