<?php
namespace App\Tests\Editor;

use App\Controller\Editor\ArticleEditorController;
use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use App\Service\Cms\ArticleAdvisor;
use App\Service\Cms\ArticleEditor;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use function Symfony\Component\Clock\now;


/**
 * The "Verifica" toolbar button (app_editor_article_advise) runs ArticleAdvisor over the saved
 * article and reports soft warnings; every publishing-status change runs it too, quietly (the modal
 * opens only when there is advice). First check: leftover references to Google Docs
 * ("docs.google.com/document/"), whether visible as text or hidden in a link's href — the classic
 * residue of drafting an article in a shared document. Each occurrence must come with an excerpt
 * the author can use to locate it, and an auto-linked URL (<a href="URL">URL</a>) must count once.
 * Second check: the "UPD" format (<ins>) used as a highlighter in a new article, which has nothing to update yet.
 *
 * @see \App\Service\Cms\ArticleAdvisor
 */
class ArticleAdvisorTest extends BaseT
{
    protected function advise(string $body, ?callable $fxPrepare = null) : array
    {
        $factory = static::getFactory();

        $articleEditor =
            $factory->createArticleEditor()
                ->setTitle('Article advisor probe ' . bin2hex(random_bytes(4)))
                ->setBody($body);

        if( $fxPrepare !== null ) {
            $fxPrepare($articleEditor);
        }

        $advisor = static::getService(ArticleAdvisor::class);
        $this->assertInstanceOf(ArticleAdvisor::class, $advisor);

        return $advisor->advise($articleEditor);
    }


    public function testCleanBodyYieldsNoAdvice() : void
    {
        $arrAdvice = $this->advise('<p>Una guida a Windows con un <a href="https://example.com/pagina">link normale</a></p>');
        $this->assertSame([], $arrAdvice);
    }


    public function testGoogleDocsLinkIsReported() : void
    {
        $arrAdvice = $this->advise(
            '<p>Abbiamo preparato <a href="https://docs.google.com/document/d/1AbC/edit">la bozza condivisa</a> per il progetto</p>'
        );

        $this->assertCount(1, $arrAdvice);

        $advice = array_first($arrAdvice);
        $this->assertSame(ArticleAdvisor::CHECK_GOOGLE_DOCS, $advice["id"]);
        $this->assertSame(ArticleAdvisor::LEVEL_WARNING, $advice["level"]);
        $this->assertStringContainsString("un riferimento", $advice["message"]);

        $this->assertCount(1, $advice["arrMatches"]);
        $match = array_first($advice["arrMatches"]);

        // the needle lives in the href: the excerpt must still let the author find the spot
        $this->assertStringContainsString('la bozza condivisa', $match["excerpt"]);
        $this->assertStringContainsString('Abbiamo preparato', $match["excerpt"]);
        $this->assertStringContainsString(ArticleAdvisor::GOOGLE_DOCS_NEEDLE, (string)$match["url"]);
    }


    public function testGoogleDocsPlainTextIsReported() : void
    {
        $arrAdvice = $this->advise(
            '<p>Il documento è su docs.google.com/document/d/999 come promemoria</p>'
        );

        $this->assertCount(1, $arrAdvice);
        $arrMatches = array_first($arrAdvice)["arrMatches"];
        $this->assertCount(1, $arrMatches);

        $match = array_first($arrMatches);
        $this->assertNull($match["url"]);
        $this->assertStringContainsString('docs.google.com/document/d/999', $match["excerpt"]);
        $this->assertStringContainsString('promemoria', $match["excerpt"]);
    }


    // AutoLink stores a pasted URL as <a href="URL">URL</a>: one instance, not two
    public function testAutoLinkedUrlIsReportedOnce() : void
    {
        $url = 'https://docs.google.com/document/d/1XyZ/edit';
        $arrAdvice = $this->advise("<p>Vedi <a href=\"$url\">$url</a> per i dettagli</p>");

        $this->assertCount(1, $arrAdvice);
        $this->assertCount(1, array_first($arrAdvice)["arrMatches"]);
    }


    public function testEveryInstanceIsReported() : void
    {
        $arrAdvice = $this->advise(
            '<p>Prima citazione: <a href="https://docs.google.com/document/d/1/edit">bozza uno</a></p>' .
            '<p>Un rimando testuale a docs.google.com/document/d/2 nel secondo paragrafo</p>' .
            '<h2>Un titolo pulito</h2>' .
            '<p>E un <a href="https://docs.google.com/document/d/3/edit">altro documento</a> alla fine</p>'
        );

        $this->assertCount(1, $arrAdvice);

        $advice = array_first($arrAdvice);
        $this->assertCount(3, $advice["arrMatches"]);
        $this->assertStringContainsString("3 riferimenti", $advice["message"]);
    }


    public function testLongParagraphsAreExcerpted() : void
    {
        $filler = str_repeat('parole di riempimento ', 30);
        $arrAdvice = $this->advise("<p>{$filler}docs.google.com/document/d/42 {$filler}</p>");

        $arrMatches = array_first($arrAdvice)["arrMatches"];
        $excerpt    = array_first($arrMatches)["excerpt"];

        $this->assertStringContainsString('docs.google.com/document/d/42', $excerpt);
        $this->assertStringContainsString('…', $excerpt);
        $this->assertLessThan(220, mb_strlen($excerpt));
    }


    const string HIGHLIGHTER_BODY =
        '<p>Un testo normale</p>' .
        '<p><ins><strong>Cos\'è un repository</strong>? Essenzialmente è la pagina con l\'archivio del progetto</ins></p>' .
        '<p><ins>Solitamente il programma si trova cliccando su <code>Release</code></ins></p>';


    /** what a new article looks like when the check runs */
    public static function newArticleProvider() : iterable
    {
        yield 'draft'               => [fn(ArticleEditor $article) => $article->setPublishingStatus(PublishingStatus::DRAFT)];
        yield 'ready for review'    => [fn(ArticleEditor $article) => $article->setPublishingStatus(PublishingStatus::READY_FOR_REVIEW)];
        yield 'date still ahead'    => [
            fn(ArticleEditor $article) =>
                $article->setPublishingStatus(PublishingStatus::PUBLISHED)->setPublishedAt( now('+10 days') )
        ];
        yield 'published just now'  => [
            fn(ArticleEditor $article) =>
                $article->setPublishingStatus(PublishingStatus::PUBLISHED)->setPublishedAt( now('-5 seconds') )
        ];
        yield 'created days ago'    => [fn(ArticleEditor $article) => $article->getEntity()->setCreatedAt( now('-10 days') )];
    }


    #[DataProvider('newArticleProvider')]
    public function testUpdateFormatUsedAsHighlighterIsReported(callable $fxPrepare) : void
    {
        $arrAdvice = $this->advise(static::HIGHLIGHTER_BODY, $fxPrepare);

        $this->assertCount(1, $arrAdvice);

        $advice = array_first($arrAdvice);
        $this->assertSame(ArticleAdvisor::CHECK_UPDATES, $advice["id"]);
        $this->assertSame(ArticleAdvisor::LEVEL_WARNING, $advice["level"]);
        $this->assertStringContainsString("2 riquadri", $advice["message"]);

        $this->assertCount(2, $advice["arrMatches"]);
        $this->assertStringStartsWith("Cos'è un repository? Essenzialmente", $advice["arrMatches"][0]["excerpt"]);
        $this->assertStringContainsString('cliccando su Release', $advice["arrMatches"][1]["excerpt"]);
    }


    /** an article that already had its readers, or whose title announces the update: the box can be a real one */
    public static function updatableArticleProvider() : iterable
    {
        yield 'out since yesterday' => [
            fn(ArticleEditor $article) =>
                $article->setPublishingStatus(PublishingStatus::PUBLISHED)->setPublishedAt( now('-1 day') )
        ];
        // ArticlePlanner drops the old date: only the creation date tells it from a new one
        yield 'old one back in review' => [
            function(ArticleEditor $article) {
                $article->setPublishingStatus(PublishingStatus::READY_FOR_REVIEW)->setPublishedAt(null);
                $article->getEntity()->setCreatedAt( now('-1 year') );
            }
        ];
        yield 'old one, new date'   => [
            function(ArticleEditor $article) {
                $article->setPublishingStatus(PublishingStatus::PUBLISHED)->setPublishedAt( now('+3 days') );
                $article->getEntity()->setCreatedAt( now('-1 year') );
            }
        ];
        yield 'blocked'             => [fn(ArticleEditor $article) => $article->setPublishingStatus(PublishingStatus::KO)];
        yield '[Upd: …] title'      => [fn(ArticleEditor $article) => $article->setTitle('[Upd: patch disponibile] Allarme rosso')];
        yield '[Aggiornato] title'  => [fn(ArticleEditor $article) => $article->setTitle('[Aggiornato] Come scaricare i video')];
    }


    #[DataProvider('updatableArticleProvider')]
    public function testUpdateFormatIsLeftAloneWhenItCanBeAnUpdate(callable $fxPrepare) : void
    {
        $this->assertSame([], $this->advise(static::HIGHLIGHTER_BODY, $fxPrepare));
    }


    /** the wordings of the updates in the published articles, and texts that only talk about updates */
    public static function updateTextProvider() : iterable
    {
        yield ['Update: aggiunto comando PowerShell', false];
        yield ['Aggiornamento novembre 2025: aggiunti 2 nuovi browser', false];
        yield ['Trattazione aggiornata a dicembre 2026', false];
        yield ["L'articolo è stato completamente revisionato", false];
        yield ['Aggiunto metodo di salvataggio da riga di comando', false];
        yield ['Per installare gli aggiornamenti di Windows apri le Impostazioni', true];
        yield ['Questo articolo è parte della guida a Docker', true];
    }


    #[DataProvider('updateTextProvider')]
    public function testUpdateFormatWordedAsAnUpdateIsLeftAlone(string $text, bool $isReported) : void
    {
        $this->assertCount($isReported ? 1 : 0, $this->advise("<p><ins>$text</ins></p>"));
    }


    /**
     * The automatic check opens the modal only if the endpoint reports adviceNum > 0: a clean article must
     * say 0 (no "Tutto a posto!" modal nobody asked for), a flagged one its count. Without the key, the
     * automatic check would fall silent for good, and without any error to notice.
     */
    public function testEndpointReportsTheAdviceCount() : void
    {
        static::loginAsSystem();

        $arrFlagged = $this->advise('<p>Vedi <a href="https://docs.google.com/document/d/1/edit">la bozza</a></p>');
        $this->assertNotEmpty($arrFlagged);

        foreach([[], $arrFlagged] as $arrAdvice) {

            $json = $this->callAdviseEndpoint($arrAdvice);
            $this->assertSame(count($arrAdvice), $json["adviceNum"] ?? null);
            $this->assertNotEmpty($json["body"]);
        }
    }


    // same trick as FileDownloadPublicationGateTest: the stateless firewall drops loginAsSystem() on a real
    // HTTP call, so push a Request and call the action directly. System authors the quality-test article
    protected function callAdviseEndpoint(array $arrAdvice) : array
    {
        $advisor = $this->createConfiguredStub(ArticleAdvisor::class, ['advise' => $arrAdvice]);

        $articleId = Article::ID_QUALITY_TEST;
        static::getService('request_stack')->push( Request::create("/ajax/editor/article/$articleId/advise") );

        $response = static::getService(ArticleEditorController::class)->advise($articleId, $advisor);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string)$response->getContent());

        return json_decode($response->getContent(), true);
    }
}
