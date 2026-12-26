<?php
namespace App\Service;

use App\Service\Cms\UrlGenerator;
use DOMDocument;
use DOMNode;
use DOMXPath;
use HTMLPurifier;
use HTMLPurifier_Config;


// 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/encoding.md
class HtmlProcessorForStorage extends HtmlProcessorBase
{
    // What any article may contain. Intentionally minimal: no h3, no tables, no "artistic" layouts.
    // pre (code blocks) is byte-significant: every text fixer skips it — see applyOutsidePreBlocks().
    // class stays code-only, and Attr.AllowedClasses caps its values to the language-* set below
    // kbd marks what is typed in a terminal, and is dropped anywhere else: see unwrapKbdOutsideTerminals()
    const string ALLOWED_TAGS = 'p,a[href],strong,em,s,ol,ul,li,h2,code[class],pre,kbd,ins,img[src],iframe[src]';

    // a code block with this language is a terminal session (the editor's "Terminale" button): readers get it as a window
    // from TerminalRenderer. Not one of the languages highlight.js knows here, nor a choice of the "Codice" button
    const string TERMINAL_LANGUAGE = 'shell';

    /**
     * Languages a code block may declare (class="language-*" on the <code> inside <pre>),
     * highlighted client-side by highlight.js on the article page. The ids ARE highlight.js ids, but for the terminal's.
     * The editor dropdown is built from this very list (CodeLanguages Twig global → data attribute),
     * so it can never offer a language the purifier would then strip on save. The default, "none",
     * is spelled as no class at all: language-plaintext is deliberately absent.
     */
    const array ALLOWED_CODE_LANGUAGES = [
        'bash', 'dos', 'powershell', 'ini', 'xml', 'css', 'javascript', 'php', 'python', 'sql', 'json',
        self::TERMINAL_LANGUAGE,
    ];

    // Unlocked per-article by Article::isAllowExtendedHtml()
    // tfoot is listed for completeness: CKEditor has no footer concept and will never produce one
    // h6 is the floor: HTML has no h7+, and HTMLPurifier warns "Element 'h7' is not supported" if listed
    const string ALLOWED_TAGS_EXTENDED =
        'h3,h4,h5,h6,table,thead,tbody,tfoot,tr,th[colspan][rowspan],td[colspan][rowspan],caption';

    // Formatting that never means anything inside a heading, which is emphatic by itself. <s> is
    // deliberately NOT here: strikethrough is semantic, not decoration
    const array HEADING_NOISE_TAGS = ['strong', 'em'];

    protected UrlGenerator $urlGenerator;
    protected ?int $spotlightId = null;
    protected ?string $abstract = null;
    protected array $fileIds = [];

    /** @var array<string, HTMLPurifier> one instance per allowlist, built on first use */
    protected array $arrHtmlPurifiers = [];


    public function purify(?string $text, bool $allowExtendedHtml = false) : string
    {
        if( empty($text) ) {
            return $text;
        }

        // never memoize a single purifier here: the allowlist is per-article!
        $purifierKey = $allowExtendedHtml ? 'extended' : 'base';

        if( !isset($this->arrHtmlPurifiers[$purifierKey]) ) {

            $allowedTags =
                static::ALLOWED_TAGS . ( $allowExtendedHtml ? ',' . static::ALLOWED_TAGS_EXTENDED : '' );

            $tliPurifierConfig = HTMLPurifier_Config::createDefault();
            $tliPurifierConfig->set('Core.Encoding', 'UTF-8');
            $tliPurifierConfig->set('HTML.Allowed', $allowedTags);

            // global cap on class values — reachable only through code[class], the sole [class] in
            // the allowlist: anything but a whitelisted language-* is dropped, and an emptied class
            // attribute is removed with it
            $tliPurifierConfig->set('Attr.AllowedClasses', array_map(
                fn(string $language) : string => 'language-' . $language,
                static::ALLOWED_CODE_LANGUAGES
            ));

            // When enabled, HTML Purifier will treat any elements that contain only non-breaking spaces as well as
            //   regular whitespace as empty, and remove them when %AutoForamt.RemoveEmpty is enabled.
            $tliPurifierConfig->set('AutoFormat.RemoveEmpty.RemoveNbsp', true);

            //When enabled, HTML Purifier will attempt to remove empty elements that contribute no semantic information to the document
            $tliPurifierConfig->set('AutoFormat.RemoveEmpty', true);

            // Wrap loose, top-level inline text into <p>. libxml's old HTML4 parser did this implicitly;
            // the new HTML5 parser (libxml 2.14+) drops bare top-level text, and parseHTML() now puts it back
            // in a <p> itself (implyParagraphs(), which the display of the bodies imported from TLI1 needs).
            // This runs first on what is saved, and also turns a blank line in the text into a new paragraph.
            // The extra blank line it inserts between blocks is normalized away by the later DOM round-trip.
            $tliPurifierConfig->set('AutoFormat.AutoParagraph', true);

            // This is the content of the alt tag of an image if the user had not previously specified an alt attribute. This applies to all images without a valid alt attribute
            $tliPurifierConfig->set('Attr.DefaultImageAlt', '');

            $tliPurifierConfig->set('HTML.SafeIframe', true);
            // YouTube only. Vimeo used to be allowed here but nothing ever turned it into a placeholder,
            // so an embed would have been stored as a raw third-party iframe — and the DB has never held one
            $tliPurifierConfig->set('URI.SafeIframeRegexp', '%^(https?:)?//www\.youtube(?:-nocookie)?\.com/embed/%');

            $this->arrHtmlPurifiers[$purifierKey] = new HTMLPurifier($tliPurifierConfig);
        }

        // all the quotes in non-attributes will be decoded
        // input:  This is a &quot;Tag&quot;: <img src="image.png">, but 100 &gt; 1
        // output: This is a "Tag": <img src="image.png" alt="" />, but 100 &gt; 1
        return $this->arrHtmlPurifiers[$purifierKey]->purify($text);
    }


    public function fixFormattingErrors(string $text) : string
    {
        // legacy code from https://github.com/TurboLabIt/tli1-sasha-grey/blob/master/website/www/include/func_tli_textprocessor.php
        // These are prose repairs: inside <pre> they would corrupt code (a block opening with >> would become »)
        return $this->applyOutsidePreBlocks($text, function(string $chunk) : string {

            $processing = preg_replace('/(<img [^>]*>)/i', '</p><p>\\0</p><p>', $chunk);

            $arrReplace = [
                '<br>'				=> '<p></p>',
                '<br/>'				=> '<p></p>',
                '<br />'			=> '<p></p>',

                '<b>'               => '<strong>',
                '</b>'              => '</strong>',

                '<i>'               => '<em>',
                '</i>'              => '</em>',

                '"<code>'           => '<code>',
                '</code>"'          => '</code>',

                '«<code>'           => '<code>',
                '</code>»'          => '</code>',

                '<p><p>'            => '<p>',
                '</p></p>'          => '</p>',

                '>&gt;&gt;'			=> '>&raquo;',
                '::hamburger::'		=> '≡',
                '::vdots::'			=> '⋮',
                '::hdots::'			=> '⋯'
            ];

            return str_ireplace( array_keys($arrReplace), $arrReplace, $processing);
        });
    }


    public function processArticleBody(string $body) : string
    {
        $domDoc = $this->parseHTML($body);
        if( $domDoc === false ) {
            return $body;
        }

        return
            $this
                ->unwrapSingleHeadingLists($domDoc)
                ->unwrapHeadingFormatting($domDoc)
                ->unwrapKbdOutsideTerminals($domDoc)
                ->removeLinksFromImages($domDoc)
                ->removeExternalImages($domDoc)
                ->imagesFromUrlToPlaceholder($domDoc)
                ->internalLinksFromUrlToPlaceholder($domDoc)
                ->YouTubeIframesFromUrlToPlaceholder($domDoc)
                ->extractAbstract($domDoc)
                ->renderDomDocAsHTML($domDoc);
    }


    /**
     * Word exports a *numbered* heading as a heading wrapped in its own one-item list, so a run of them
     * becomes N separate lists that all restart at "1.". Keep the heading, drop the list around it.
     */
    protected function unwrapSingleHeadingLists(DOMDocument $domDoc) : static
    {
        $xpath      = new DOMXPath($domDoc);
        $arrItems   = $xpath->query(
            '//*[(self::ol or self::ul) and count(*) = 1]/li[count(*) = 1 and (h2 or h3 or h4 or h5 or h6)]'
        );

        foreach( iterator_to_array($arrItems) as $li ) {

            $heading = $xpath->query('h2|h3|h4|h5|h6', $li)->item(0);

            // the list item must hold the heading and nothing else, or unwrapping would lose text
            if( $heading === null || trim($li->textContent) !== trim($heading->textContent) ) {
                continue;
            }

            $list = $li->parentNode;
            $list->parentNode?->replaceChild($heading, $list);
        }

        return $this;
    }


    /**
     * A heading is already emphatic, so bold and italics inside it say nothing — not around the whole of it
     * (Word and Google Docs both emit that) and not around part of it either. The text is kept, only the
     * formatting element is dropped, at any nesting depth: <h2><a><strong>x</strong></a></h2> keeps its link.
     *
     * @see self::HEADING_NOISE_TAGS for what is deliberately left alone
     */
    protected function unwrapHeadingFormatting(DOMDocument $domDoc) : static
    {
        $xpath = new DOMXPath($domDoc);

        $noiseTest = implode( ' or ', array_map(fn(string $tag) : string => "self::$tag", static::HEADING_NOISE_TAGS) );

        $arrNoiseNodes = $xpath->query(
            '//*[self::h2 or self::h3 or self::h4 or self::h5 or self::h6]//*[' . $noiseTest . ']'
        );

        // nested noise (<strong><em>x</em></strong>) is handled by itself: unwrapping the outer element
        // leaves the inner one in place, and it is already in this (static) list
        foreach( iterator_to_array($arrNoiseNodes) as $noiseNode ) {
            $this->unwrap($noiseNode);
        }

        return $this;
    }


    /** The editor drops a <kbd> that isn't in a terminal: what is stored agrees with it, whoever sent it */
    protected function unwrapKbdOutsideTerminals(DOMDocument $domDoc) : static
    {
        $arrNodes = new DOMXPath($domDoc)->query(
            '//kbd[not(parent::code[@class="language-' . static::TERMINAL_LANGUAGE . '"]/parent::pre)]'
        );

        foreach( iterator_to_array($arrNodes) as $kbd ) {
            $this->unwrap($kbd);
        }

        return $this;
    }


    /** The element goes, what it contains stays in its place */
    protected function unwrap(DOMNode $node) : void
    {
        $parent = $node->parentNode;
        if( $parent === null ) {
            return;
        }

        while( $node->firstChild ) {
            $parent->insertBefore($node->firstChild, $node);
        }

        $parent->removeChild($node);
    }


    protected function removeLinksFromImages(DOMDocument $domDoc) : static
    {
        $arrNodesToReplace = [];
        $arrNodes = $domDoc->getElementsByTagName('a');

        foreach($arrNodes as $a) {

            $arrImgs = $a->getElementsByTagName('img');
            foreach($arrImgs as $img) {

                $arrNodesToReplace[] = [
                    "replace"   => $a,
                    "with"      => $img
                ];

                break;
            }
        }

        foreach($arrNodesToReplace as $arrMap) {
            $arrMap["replace"]->parentNode->replaceChild($arrMap["with"], $arrMap["replace"]);
        }

        return $this;
    }


    protected function removeExternalImages(DOMDocument $domDoc) : static
    {
        $urlGenerator = $this->factory->getImageUrlGenerator();

        $arrNodesToReplace = [];
        $arrNodes = $domDoc->getElementsByTagName('img');

        foreach($arrNodes as $img) {

            $src = $img->getAttribute('src');

            if( $urlGenerator->isInternalUrl($src) ) {
                continue;
            }

            $nodeImageRemovedAlert = $domDoc->createTextNode('*** IMMAGINE ESTERNA RIMOSSA AUTOMATICAMENTE ***');
            $arrNodesToReplace[] = [
                "replace"   => $img,
                "with"      => $nodeImageRemovedAlert
            ];
        }

        foreach($arrNodesToReplace as $arrMap) {
            $arrMap["replace"]->parentNode->replaceChild($arrMap["with"], $arrMap["replace"]);
        }

        return $this;
    }


    protected function imagesFromUrlToPlaceholder(DOMDocument $domDoc) : static
    {
        $arrNodesToReplace = [];
        $arrNodes = $domDoc->getElementsByTagName('img');

        foreach($arrNodes as $img) {

            $src = $img->getAttribute('src');
            $srcPath = parse_url($src, PHP_URL_PATH) ?? $src;

            $arrMatches = [];
            $extractResult = preg_match('/(\d+)(?!.*\d)/', $srcPath, $arrMatches);
            if( !$extractResult ) {

                $nodeImageRemovedAlert = $domDoc->createElement('p');
                $nodeImageRemovedAlert->textContent = '*** IMMAGINE MALFORMATA RIMOSSA AUTOMATICAMENTE ***';
                $arrNodesToReplace[] = [
                    "replace"   => $img,
                    "with"      => $nodeImageRemovedAlert
                ];

                continue;
            }

            $imageId = array_first($arrMatches);
            $code = '==###immagine::id::' . $imageId . '###==';
            $safeImageNode = $domDoc->createElement('img');
            $safeImageNode->setAttribute('src', $code);
            $arrNodesToReplace[] = [
                "replace"   => $img,
                "with"      => $safeImageNode
            ];

            if( empty($this->spotlightId) ) {
                $this->spotlightId = (int)$imageId;
            }
        }

        foreach($arrNodesToReplace as $arrMap) {
            $arrMap["replace"]->parentNode->replaceChild($arrMap["with"], $arrMap["replace"]);
        }

        return $this;
    }


    public function getSpotlightId() : ?int { return $this->spotlightId; }


    protected function internalLinksFromUrlToPlaceholder(DOMDocument $domDoc) : static
    {
        $articleUrl = $this->factory->getArticleUrlGenerator();
        $tagUrl     = $this->factory->getTagUrlGenerator();
        $fileUrl    = $this->factory->getFileUrlGenerator();

        $arrNodes = $domDoc->getElementsByTagName('a');

        foreach($arrNodes as $a) {

            $href = $a->getAttribute("href");

            $articleId  = $articleUrl->extractIdFromUrl($href);
            if( !empty($articleId) ) {
                $a->setAttribute("href", '==###contenuto::id::' . $articleId . '###==');
                continue;
            }


            $tagId = $tagUrl->extractIdFromUrl($href);
            if( !empty($tagId) ) {
                $a->setAttribute("href", '==###tag::id::' . $tagId . '###==');
                continue;
            }


            $fileId = $fileUrl->extractIdFromUrl($href);
            if( !empty($fileId) ) {

                $this->fileIds[] = $fileId;
                $a->setAttribute("href", '==###file::id::' . $fileId . '###==');
            }
        }

        return $this;
    }



    protected function YouTubeIframesFromUrlToPlaceholder(DOMDocument $domDoc) : static
    {
        $arrNodes = $domDoc->getElementsByTagName('iframe');

        $iframesToProcess = [];
        foreach ($arrNodes as $iframe) {

            $url = $iframe->getAttribute("src");

            if( !preg_match('/^(https?:)?\/\/(?:www\.)?youtube(?:-nocookie)?\.com\//i', $url) ) {
                continue;
            }

            $iframesToProcess[] = $iframe;
        }

        $regex = '/(?<=(\/embed\/))([a-z0-9_-]+)/i';

        foreach($iframesToProcess as $iframe) {

            $url = $iframe->getAttribute("src");

            $arrMatches = [];
            preg_match($regex, $url, $arrMatches);

            if( empty($arrMatches[0]) ) {
                continue;
            }

            $placeholderText = '==###youtube::code::' . $arrMatches[0] . '###==';

            // Create a new text node with the placeholder
            $placeholderNode = $domDoc->createTextNode($placeholderText);

            // Get the parent of the iframe
            $parentNode = $iframe->parentNode;

            //// Ensure parentNode exists
            if( !$parentNode ) {
                continue;
            }

            // Replace the iframe with the new text node
            $parentNode->replaceChild($placeholderNode, $iframe);
        }

        return $this;
    }


    public function extractAbstract(DOMDocument $domDoc) : static
    {
        $arrNodes = $domDoc->getElementsByTagName('p');
        foreach($arrNodes as $node) {

            /**
             * if we access $node->nodeValue directly, all the entities would be decoded, even if the underlying
             * text is actually encoded
             */
            $processing = $this->renderDomDocAsHTML($domDoc, $node);
            $processing = strip_tags($processing, ['em', 'code']);
            $text       = trim($processing);

            if( !empty($text) ) {

                $this->abstract = $text;
                return $this;
            }
        }

        return $this;
    }

    public function getAbstract() : ?string { return $this->abstract; }


    public function getFileIds() : array { return $this->fileIds; }
}
