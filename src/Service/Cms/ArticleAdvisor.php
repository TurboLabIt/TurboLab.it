<?php
namespace App\Service\Cms;

use App\Service\HtmlProcessorBase;
use App\Service\HtmlProcessorForDisplay;
use DOMDocument;
use DOMElement;
use DOMXPath;
use function Symfony\Component\Clock\now;


/**
 * Pre-publication advisor ("Verifica" toolbar button, app_editor_article_advise).
 * Runs soft checks on a saved article and reports anything unusual to the author.
 * Advice is a hint to a human, never an error: the article stays saveable and publishable as-is.
 */
class ArticleAdvisor
{
    const string CHECK_GOOGLE_DOCS  = 'google-docs-reference';

    const string CHECK_UPDATES      = 'update-misuse';

    const string LEVEL_WARNING      = 'warning';

    const string GOOGLE_DOCS_NEEDLE = 'docs.google.com/document/';

    // older than this, an article back in draft or in review is one being reworked, not a new one
    const string NEW_ARTICLE_MAX_AGE = '60 days';

    // "[Upd: patch disponibile] …", "[Aggiornato] …": the title itself announces the update
    const string UPDATE_TITLE_REGEX = '~^\W*(?:agg|aggiornamento|aggiornato|upd|update)\s*[:\]]~iu';

    // "Update: …", "Aggiornamento novembre 2025: …", "Trattazione aggiornata a…", "Aggiunto script…"
    const string UPDATE_TEXT_REGEX =
        '~^\W*(?:(?:agg|aggiornamento|upd|update)\b|(?:\w+\W+){0,5}?(?:aggiornat|aggiunt|ampliat|revisionat|riscritt)[oaie]\b)~iu';

    // plain-text chars kept on each side of a match when building its excerpt
    const int EXCERPT_RADIUS = 60;


    public function __construct(protected HtmlProcessorForDisplay $htmlProcessor) {}


    /** One item per triggered check: {id, level, title, message, arrMatches[]{excerpt, url}} */
    public function advise(Article $article) : array
    {
        $arrCheckResults = [
            $this->checkGoogleDocsReferences($article),
            $this->checkMisusedUpdates($article)
        ];

        $arrAdvice = [];
        foreach($arrCheckResults as $advice) {

            if( !empty($advice) ) {
                $arrAdvice[] = $advice;
            }
        }

        return $arrAdvice;
    }


    protected function checkGoogleDocsReferences(Article $article) : ?array
    {
        $body = (string)$article->getBody();
        if( mb_stripos($body, static::GOOGLE_DOCS_NEEDLE) === false ) {
            return null;
        }

        $arrMatches = $this->findInBody($body, static::GOOGLE_DOCS_NEEDLE);

        $num = count($arrMatches);
        $message =
            $num === 1
                ? "Nel testo c'è un riferimento a un documento Google Docs («docs.google.com/document/…»). " .
                  "Non è necessariamente un errore, ma è insolito: spesso è un residuo della bozza di lavoro. " .
                  "Controlla che il collegamento sia davvero voluto e raggiungibile dai lettori."
                : "Nel testo ci sono $num riferimenti a documenti Google Docs («docs.google.com/document/…»). " .
                  "Non è necessariamente un errore, ma è insolito: spesso sono residui della bozza di lavoro. " .
                  "Controlla che i collegamenti siano davvero voluti e raggiungibili dai lettori.";

        return [
            "id"            => static::CHECK_GOOGLE_DOCS,
            "level"         => static::LEVEL_WARNING,
            "title"         => "Riferimenti a Google Docs",
            "message"       => $message,
            "arrMatches"    => $arrMatches
        ];
    }


    /**
     * The "UPD" button (<ins>, the green box) tells the readers what was added after the publication: in a new article
     * there is nothing to update yet, and the author is using it as a highlighter. Once an article is out the text
     * can't tell the two apart (many of the real updates never say they are one), so the check is for new articles only
     */
    protected function checkMisusedUpdates(Article $article) : ?array
    {
        $body = (string)$article->getBody();
        if(
            mb_stripos($body, '<ins') === false || !$this->isNew($article) ||
            preg_match(static::UPDATE_TITLE_REGEX, (string)$article->getTitle()) === 1
        ) {
            return null;
        }

        $domDoc = $this->htmlProcessor->parseHTML($body);
        if( !($domDoc instanceof DOMDocument) ) {
            return null;
        }

        $arrMatches = [];
        foreach($domDoc->getElementsByTagName('ins') as $update) {

            $text = $this->normalizeWhitespace($update->textContent);
            if( $text === '' || preg_match(static::UPDATE_TEXT_REGEX, $text) === 1 ) {
                continue;
            }

            $arrMatches[] = [
                "excerpt"   => $this->cutExcerpt($text, 0, static::EXCERPT_RADIUS),
                "url"       => null
            ];
        }

        if( empty($arrMatches) ) {
            return null;
        }

        $num = count($arrMatches);
        $message =
            ( $num === 1
                ? "Nel testo c'è un riquadro verde «UPD» che non sembra un aggiornamento. "
                : "Nel testo ci sono $num riquadri verdi «UPD» che non sembrano aggiornamenti. "
            ) .
            "Il pulsante «UPD» serve solo a segnalare ai lettori le novità aggiunte dopo la pubblicazione, " .
            "e questo articolo è nuovo: non c'è ancora niente da aggiornare. " .
            "Per mettere in evidenza una frase usa il grassetto. " .
            "Per togliere il riquadro, seleziona il testo e premi di nuovo «UPD».";

        return [
            "id"            => static::CHECK_UPDATES,
            "level"         => static::LEVEL_WARNING,
            "title"         => "«UPD» usato per qualcosa che non è un aggiornamento",
            "message"       => $message,
            "arrMatches"    => $arrMatches
        ];
    }


    /**
     * Nobody has read an earlier version. The hour of tolerance is for the check that runs by itself right after a
     * publication dated "now". A missing publishing date proves nothing: ArticlePlanner drops a past one at every
     * status change, so an old article sent back for review has none either. Hence the look at the creation date
     */
    protected function isNew(Article $article) : bool
    {
        $createdAt = $article->getEntity()?->getCreatedAt();

        if( $article->isKo() || ( $createdAt !== null && $createdAt < now('-' . static::NEW_ARTICLE_MAX_AGE) ) ) {
            return false;
        }

        return !$article->isPublished() || $article->getPublishedAt() > now('-1 hour');
    }


    /**
     * Locate every occurrence of $needle in the body — in link hrefs as well as in plain text —
     * returning, for each one, a plain-text excerpt the author can use to find it in the editor:
     * [ {excerpt: string, url: ?string}, ... ]
     */
    protected function findInBody(string $body, string $needle) : array
    {
        $domDoc = $this->htmlProcessor->parseHTML($body);
        if( !($domDoc instanceof DOMDocument) ) {
            return $this->rawMatches($body, $needle);
        }

        $arrMatches = [];

        // 1) links: the needle hides in the href, the author only sees the label
        $xpath = new DOMXPath($domDoc);
        foreach( iterator_to_array( $xpath->query('//a[@href]') ?: [] ) as $link ) {

            if( !($link instanceof DOMElement) ) {
                continue;
            }

            $href = $link->getAttribute('href');
            if( mb_stripos($href, $needle) === false ) {
                continue;
            }

            $arrMatches[] = [
                "excerpt"   => $this->buildLinkExcerpt($link),
                "url"       => $href
            ];

            // the matched link must not reach the text pass, or the same instance would be
            // reported again (AutoLink stores a pasted URL as <a href="URL">URL</a>: label and
            // href both match). A label free of the needle stays: it's context around the text hits
            $label = $link->textContent;
            if( mb_stripos($label, $needle) === false ) {

                $link->parentNode?->replaceChild($domDoc->createTextNode($label), $link);

            } else {

                $link->parentNode?->removeChild($link);
            }
        }

        // 2) plain text: whatever the link pass didn't consume
        foreach( $this->extractExcerpts( $this->domToPlainText($domDoc), $needle ) as $excerpt ) {
            $arrMatches[] = ["excerpt" => $excerpt, "url" => null];
        }

        if( empty($arrMatches) ) {
            // the caller's fast path saw the needle, but neither DOM pass could place it
            // (e.g. inside an unforeseen attribute): a raw-source excerpt beats staying silent
            return $this->rawMatches($body, $needle);
        }

        return $arrMatches;
    }


    protected function rawMatches(string $body, string $needle) : array
    {
        return array_map(
            fn(string $excerpt) => ["excerpt" => $excerpt, "url" => null],
            $this->extractExcerpts($body, $needle)
        );
    }


    // the label alone can be too generic ("clicca qui"): pad it with the text around the link
    protected function buildLinkExcerpt(DOMElement $link) : string
    {
        $label = $this->normalizeWhitespace($link->textContent);
        if( $label === '' ) {
            return "(link senza testo)";
        }

        $parentText = $this->normalizeWhitespace($link->parentNode->textContent ?? '');
        $labelPos   = mb_strpos($parentText, $label);

        if( $labelPos === false ) {
            return $label;
        }

        return $this->cutExcerpt($parentText, $labelPos, mb_strlen($label));
    }


    /** @return string[] one excerpt per occurrence of $needle in $text */
    protected function extractExcerpts(string $text, string $needle) : array
    {
        $text = $this->normalizeWhitespace($text);

        $arrExcerpts    = [];
        $offset         = 0;

        while( ($position = mb_stripos($text, $needle, $offset)) !== false ) {

            $arrExcerpts[]  = $this->cutExcerpt($text, $position, mb_strlen($needle));
            $offset         = $position + mb_strlen($needle);
        }

        return $arrExcerpts;
    }


    protected function cutExcerpt(string $text, int $position, int $matchLength) : string
    {
        $start  = max(0, $position - static::EXCERPT_RADIUS);
        $end    = min(mb_strlen($text), $position + $matchLength + static::EXCERPT_RADIUS);

        return
            ( $start > 0 ? '…' : '' ) .
            mb_substr($text, $start, $end - $start) .
            ( $end < mb_strlen($text) ? '…' : '' );
    }


    // without the separator, block boundaries would glue words together ("…fine.Inizio…")
    protected function domToPlainText(DOMDocument $domDoc) : string
    {
        $html = (string)$domDoc->saveHTML();
        $html = (string)preg_replace('~</[^>]+>~', '$0 ', $html);

        return (string)HtmlProcessorBase::decode( strip_tags($html) );
    }


    protected function normalizeWhitespace(string $text) : string
    {
        return trim( (string)preg_replace('~\s+~u', ' ', $text) );
    }
}
