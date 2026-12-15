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
                $this->output = KenedoPlatform::p()->getRenderedOutput($output);

                // Restore error handler to give the platform a normal environment
                KenedoPlatform::p()->restoreErrorHandler();
                KenedoPlatform::p()->restoreExceptionHandler();

            }
        }

        return $this;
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
