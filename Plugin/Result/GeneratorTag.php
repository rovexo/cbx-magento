<?php
namespace Rovexo\Cbx\Plugin\Result;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\Page;

/**
 * Puts ConfigBox's generator meta tag, and the links its views ask for, into the head of a page that shows ConfigBox.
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

        $document = \Rovexo\CbxCore\Cbx::get(\Rovexo\CbxCore\Framework\Platform\Document::class);
        $tags = $this->getTags($document);
        $body = (string) $response->getBody();

        if ($tags === '' || !preg_match('#<head\b[^>]*>#i', $body, $head, PREG_OFFSET_CAPTURE)) {
            return $result;
        }

        $response->setBody(substr_replace($body, $tags, $head[0][1] + strlen($head[0][0]), 0));

        return $result;
    }

    /**
     * @param \Rovexo\CbxCore\Framework\Platform\Document $document
     * @return string What ConfigBox has for the head: the generator tag and links, '' for nothing
     */
    protected function getTags($document): string
    {
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $text = trim($document->getGeneratorTag());
        $tags = ($text === '') ? '' : "\n" . '<meta name="generator" content="' . $escape($text) . '"/>';
        $links = ($document instanceof \Rovexo\Cbx\Host\MagentoDocument) ? $document->getHeadLinks() : [];

        foreach ($links as $link) {
            $type = ($link['type'] === '') ? '' : ' type="' . $escape($link['type']) . '"';
            $tags .= "\n" . '<link rel="' . $escape($link['relation']) . '" href="' . $escape($link['url']) . '"' . $type . '/>';
        }

        return $tags;
    }
}
