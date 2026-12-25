<?php

namespace Rovexo\Cbx\Block\Adminhtml;

use Exception;
use KenedoController;
use KenedoObserver;
use KenedoPlatform;
use KRequest;
use Magento\Framework\View\Element\Template;

/**
 * Class Configbox
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class Configbox extends Template
{
    public $output;

    /**
     * Override _prepareLayout()
     *
     * @return $this|Template
     * @throws Exception
     */
    // phpcs:ignore
    protected function _prepareLayout()
    {

        $ionCubeOk = true;
        // Running the PLAINTEXT engine sources (a dev box on xdebug instead of ionCube)? Then no
        // loader is needed and the check is skipped.
        //
        // Ask the engine's own resolver rather than testing a path here. This block used to
        // answer the question itself, twice and badly: a literal is_dir('/var/protected_files'),
        // blind to CB_PROTECTED_FILES_DIR, to which vocabulary the install uses, and to worktree
        // slots; and before it a hardcoded '/Users/<name>/PhpstormProjects' prefix, true on
        // exactly one machine on earth and silently false for every other developer and every
        // customer this encoded code ships to.
        //
        // They agreed with init.php only by accident, and on 2026-08-17 the accident ended:
        // moving to a single parent mount removed the literal directory, so the storefront ran
        // perfectly (it goes only through init.php) while the admin decided the loader was
        // missing and replaced the entire ConfigBox admin UI with the install notice. Every admin
        // E2E spec failed on a marker that never appeared, which reads like an asset or JS fault
        // and is not.
        //
        // Guarded with function_exists() so an older lib without the resolver degrades to the
        // loader check rather than fataling.
        if (function_exists('cbResolveProtectedHelperDir') && cbResolveProtectedHelperDir() !== null) {
            $ionCubeOk = true;
        } elseif (extension_loaded('ionCube Loader') == false) {
            $ionCubeOk = false;
        } else {
            if (function_exists('ioncube_loader_version')) {
                if (version_compare(ioncube_loader_version(), '10.2') == -1) {
                    $ionCubeOk = false;
                }
            }
        }
        if ($ionCubeOk == false) {
            $url = 'https://www.configbox.at/en/technical-requirements';
            $msg = 'To run ConfigBox you need to install the PHP extension ionCube Loader (version 10.2 or higher). ';
            $msg .= 'See <a href="'.$url.'" target="_blank">technical requirements</a> with instructions.';
            $this->output = $msg;
            return $this;
        }

        // Figure out which task of which controller to execute from the request
        $component = KRequest::getKeyword('option', 'com_configbox');
        $controllerName = KRequest::getKeyword('controller', '');
        $viewName = KRequest::getKeyword('view', '');
        $task = KRequest::getKeyword('task', 'display');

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
            try {
                $controller->execute($task);
            } catch (Exception $e) {
                // ConfigBox refuses a screen with a 403 and a text for the user. Any other error is Magento's.
                if ($e->getCode() !== 403) {
                    ob_end_clean();
                    throw $e;
                }
                // In production mode Magento would show its general error page instead of the text.
                ob_clean();
                echo '<div class="message message-error error"><div>'
                    . $this->escapeHtml($e->getMessage()) . '</div></div>';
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
                $this->output = KenedoPlatform::p()->getRenderedOutput($output);

                // Restore error handler to give the platform a normal environment
                KenedoPlatform::p()->restoreErrorHandler();
                KenedoPlatform::p()->restoreExceptionHandler();

            }
        }

        return $this;
    }

    /**
     * The title of ConfigBox's view, for Magento's header row. Its heading in the content is marked, so that
     * the page does not show it twice (css/admin-page-title.css); js/admin-page-title.js does the same when
     * ConfigBox exchanges the view without a page load. A heading with more than text in it (a badge) stays.
     *
     * Without a heading, the name of the screen's menu entry.
     *
     * @return string '' when there is neither
     */
    public function takeScreenTitle()
    {
        $title = '';
        $this->output = preg_replace_callback(
            // The view's heading: class cb-title, possibly with classes of its own after it
            // (<h1 class="cb-title cb-requests-title">), which stay on the heading.
            '#<h1 class="cb-title((?: [\w-]+)*)">([^<]+)</h1>#',
            function ($match) use (&$title) {
                $title = trim(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                return ($title === '') ? $match[0]
                    : '<h1 class="cb-title cbx-title-in-header' . $match[1] . '">' . $match[2] . '</h1>';
            },
            (string)$this->output,
            1
        );
        if ($title === '' && class_exists('ConfigboxAdminMenuHelper')) {
            // The dashboard, the help and the setup assistant have no heading of their own: as the menu names them
            try {
                foreach (\ConfigboxAdminMenuHelper::getMenuSections() as $section) {
                    $title = $title ?: $this->findMenuTitle($section['items'], KRequest::getKeyword('controller', ''));
                }
            } catch (\Throwable $e) {
                $title = '';
            }
        }
        return $title;
    }

    /**
     * @param array[] $items      Menu items, see ConfigboxAdminMenuHelper
     * @param string  $controller The controller on show
     * @return string The title of the entry that leads to it, or ''
     */
    protected function findMenuTitle(array $items, $controller)
    {
        foreach ($items as $item) {
            $found = ($item['type'] === 'link' && $controller !== '' && $item['controller'] === $controller)
                ? $item['title'] : $this->findMenuTitle($item['children'], $controller);
            if ($found !== '') {
                return $found;
            }
        }
        return '';
    }

    /**
     * Override _toHtml()
     *
     * @return string
     */
    // phpcs:ignore
    protected function _toHtml()
    {
        return $this->output;
    }
}
