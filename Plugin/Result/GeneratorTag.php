<?php
namespace Rovexo\Cbx\Plugin\Result;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\Page;

/**
 * Puts ConfigBox's generator meta tag into the head of a page that shows ConfigBox.
 *
 * The text is known only once a ConfigBox view has been rendered (KenedoPlatform::setGeneratorTag()), and on a
 * product page that happens inside the layout, after Magento has rendered the head. So the finished page gets it -
 * before Magento's page cache stores the page (the sortOrder in etc/frontend/di.xml), so a cached page has it too.
 *
 * A store changes or removes the text with an observer of onConfigboxGetGeneratorTag.
 */
class GeneratorTag
{
    /**
     * @param Page $subject
     * @param Page $result
     * @param ResponseInterface $response
     * @return Page
     */
    public function afterRenderResult(Page $subject, $result, ResponseInterface $response)
    {
        // Never loads ConfigBox for a page that has none of it
        if (!$response instanceof HttpResponse || !class_exists('KenedoPlatform', false)) {
            return $result;
        }

        $text = trim((string) \KenedoPlatform::p()->getGeneratorTag());
        $body = (string) $response->getBody();

        if ($text === '' || !preg_match('#<head\b[^>]*>#i', $body, $head, PREG_OFFSET_CAPTURE)) {
            return $result;
        }

        $tag = "\n" . '<meta name="generator" content="' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '"/>';
        $response->setBody(substr_replace($body, $tag, $head[0][1] + strlen($head[0][0]), 0));

        return $result;
    }
}
