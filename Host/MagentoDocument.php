<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use KenedoPlatform;
use Rovexo\CbxCore\Cbx;
use Rovexo\CbxCore\Framework\Platform\Document;
use Rovexo\CbxCore\Framework\Platform\HeadLinks;
use Rovexo\CbxCore\Framework\Platform\Urls;

/**
 * The page CBX's views write into on Magento. Magento builds the page itself: what the views hand over here is printed by
 * the module's templates (view/…/templates/assets.phtml), and by the component's tmpl/component.php for a page of CBX's own.
 */
class MagentoDocument implements Document, HeadLinks
{
    /** @var list<string> The page's script declarations for the head */
    protected array $headScriptDeclarations = [];

    /** @var list<string> The page's script declarations for the end of the body */
    protected array $bodyScriptDeclarations = [];

    /** @var list<string> Stylesheet URLs, the store's custom.css last */
    protected array $stylesheetUrls = [];

    /** @var list<string> Style declarations, each in its tag */
    protected array $inlineStyles = [];

    /** @var array<string, array{url: string, type: string, defer: bool, async: bool}> Scripts by URL */
    protected array $scriptAssets = [];

    /** The title a storefront view asked for: Magento sets the page's title from the layout, after the view (Controller/Index/Index) */
    protected string $title = '';

    /** CBX's text for the generator meta tag, '' for none: printed by Plugin\Result\GeneratorTag */
    protected string $generatorTag = '';

    /** @var list<array{relation: string, url: string, type: string}> Links for the head, printed by Plugin\Result\GeneratorTag */
    protected array $headLinks = [];

    public function getDocumentType(): string
    {
        return 'html';
    }

    public function getDocumentTitle(): string
    {
        return $this->title;
    }

    public function setDocumentTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getDocumentBase(): string
    {
        return Cbx::get(Urls::class)->getUrlBase();
    }

    public function setDocumentBase(string $url): void
    {
        // Magento's page has its own
    }

    public function setMetaTag(string $tag, string $content): void
    {
        // Magento's layout writes the head's meta tags
    }

    public function getGeneratorTag(): string
    {
        return $this->generatorTag;
    }

    /** Printed by Plugin\Result\GeneratorTag: Magento has rendered the head before a product page's view sets it. */
    public function setGeneratorTag(string $text): void
    {
        $this->generatorTag = $text;
    }

    /** Printed with the generator tag, for the same reason. */
    public function addHeadLink(string $relation, string $url, string $type = ''): void
    {
        $this->headLinks[] = ['relation' => $relation, 'url' => $url, 'type' => $type];
    }

    /**
     * @return list<array{relation: string, url: string, type: string}>
     */
    public function getHeadLinks(): array
    {
        return $this->headLinks;
    }

    public function setCanonicalUrl(string $url): void
    {
        // Magento prints its own
    }

    /** Magento's breadcrumbs belong to its catalogue pages; CBX's views draw their own. */
    public function addToHostBreadcrumb(string $title, string $url = ''): bool
    {
        return false;
    }

    public function addScript(string $url, string $type = 'text/javascript', bool $defer = false, bool $async = false): void
    {
        $GLOBALS['document']['scripts'][$url] = $url;
        $this->scriptAssets[$url] = ['url' => $url, 'type' => $type, 'defer' => $defer, 'async' => $async];
    }

    public function addScriptDeclaration(string $js, bool $newTag = false, bool $toBody = false): void
    {
        $list = &$this->bodyScriptDeclarations;
        if (!$toBody) {
            $list = &$this->headScriptDeclarations;
        }

        if ($newTag || $list === []) {
            $list[] = $js;

            return;
        }

        $list[\array_key_last($list)] .= "\n" . $js;
    }

    /** Magento writes no import map for CBX: the caller writes both. */
    public function addScriptModules(array $imports, string $entry): array
    {
        return ['map' => false, 'entry' => false];
    }

    public function addStylesheet(string $url, string $type = 'text/css', string $media = 'all'): void
    {
        if (\in_array($url, $this->stylesheetUrls, true)) {
            return;
        }

        $this->stylesheetUrls[] = $url;
        $GLOBALS['document']['stylesheets'][$url] = $url;

        // The store's custom.css stays behind a stylesheet a later view added
        if (!KenedoPlatform::isCustomCssUrl($url)) {
            $this->stylesheetUrls = \array_values(KenedoPlatform::getUrlsWithCustomCssLast($this->stylesheetUrls));
            $GLOBALS['document']['stylesheets'] = KenedoPlatform::getUrlsWithCustomCssLast($GLOBALS['document']['stylesheets']);
        }
    }

    public function addStyleDeclaration(string $css): void
    {
        $css = '<style type="text/css">' . $css . '</style>';
        $GLOBALS['document']['styles'][] = $css;
        $this->inlineStyles[] = $css;
    }

    /**
     * One file for each area: Magento sets html { font-size: 62.5% } on both, so the --cbx-rem correction is needed in the
     * storefront as in the admin. The admin also gets the native skin, kept apart from the fixes. Storefront themes vary,
     * so magento2-site.css holds only what is true for any Blank/Luma descendant.
     */
    public function getHostStyleSheetUrls(): array
    {
        $baseNames = Cbx::get(Urls::class)->isAdminArea() ? ['magento2-admin', 'magento2-admin-native'] : ['magento2-site'];

        return \array_values(KenedoPlatform::buildHostStyleSheetUrls($baseNames));
    }

    /**
     * Magento's admin theme is light only and gives no light/dark signal. 'auto' would let prefers-color-scheme darken CBX
     * alone inside Magento's light admin, so it is light.
     */
    public function getAdminColorScheme(): string
    {
        return 'light';
    }

    public function renderHtmlEditor(string $dataFieldKey, string $content, string $width, string $height, int $cols, int $rows): string
    {
        $style = 'width:' . $width . '; height:' . $height;

        return '<textarea name="' . hsc($dataFieldKey) . '" class="kenedo-html-editor not-initialized" style="' . $style . '" rows="' . $rows . '" cols="' . $cols . '">' . hsc($content) . '</textarea>';
    }

    public function processContentModifiers(string $text): string
    {
        return $text;
    }

    /** @return list<string> The head's script declarations, for a template that prints them in tags of its own (CSP) */
    public function getHeadScriptDeclarations(): array
    {
        return $this->headScriptDeclarations;
    }

    /** @return list<string> The body's script declarations, for a template that prints them in tags of its own (CSP) */
    public function getBodyScriptDeclarations(): array
    {
        return $this->bodyScriptDeclarations;
    }

    public function renderHeadScriptDeclarations(): void
    {
        foreach ($this->headScriptDeclarations as $js) {
            echo '<script type="text/javascript">' . "\n" . $js . "\n" . '</script>' . "\n";
        }
    }

    public function renderBodyScriptDeclarations(): void
    {
        foreach ($this->bodyScriptDeclarations as $js) {
            echo '<script type="text/javascript">' . "\n" . $js . "\n" . '</script>';
        }
    }

    public function renderStyleSheetLinks(): void
    {
        foreach ($this->stylesheetUrls as $url) {
            echo '<link href="' . hsc($url) . '" rel="stylesheet" />' . "\n";
        }
    }

    public function renderStyleDeclarations(): void
    {
        foreach ($this->inlineStyles as $css) {
            echo '<style type="text/css">' . "\n" . $css . "\n" . '</style>' . "\n";
        }
    }
}
