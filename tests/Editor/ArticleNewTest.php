<?php
namespace App\Tests\Editor;

use App\Controller\Editor\ArticleNewController;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\Badge;
use App\Service\User;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Response;


/**
 * /scrivi, from the form to the article it makes: a draft of whoever wrote it. A title is of one article only: writing a
 * second one leads to the first, and a save that takes another article's title is refused, with the way to that article.
 */
class ArticleNewTest extends EditorEndpointBaseT
{
    protected const string TITLE_PREFIX = 'tli-test-article-new-';


    public function testANewArticleIsADraftOfWhoWritesIt() : void
    {
        $title = $this->buildTitle();
        $this->loginBrowserAs(User::ID_TESTER);

        $articleUrl =
            $this->submit($this->openTheForm(), $title, ArticleFormat::NEWS, [ArticleNewController::AI_CHECKBOX_FIELD_NAME => '1']);

        $arrIds = $this->findCreated('article');
        $this->assertCount(1, $arrIds);
        $this->assertSame(static::getArticle($arrIds[0])->getUrl(), $articleUrl);

        $this->assertSame(
            ['title' => $title, 'format' => ArticleFormat::NEWS->value, 'publishing_status' => PublishingStatus::DRAFT->value],
            $this->getConnection()->fetchAssociative("SELECT title, format, publishing_status FROM article WHERE id = ?", $arrIds)
        );
        $this->assertSame([User::ID_TESTER], $this->getLinkedIds('article_author', 'user_id', $arrIds[0]));
        $this->assertSame([Badge::ID_AI], $this->getLinkedIds('article_badge', 'badge_id', $arrIds[0]));

        // the page lists it to its author, and the address opens the editor
        $this->assertStringContainsString($title, static::$client->request('GET', '/scrivi')->filter('table')->text());
        $this->assertCount(1, static::$client->request('GET', $articleUrl)->filter('article[data-save-url]'));
    }


    public function testATitleAlreadyTakenLeadsToItsArticle() : void
    {
        $articleId  = $this->createDraft(User::ID_SYSTEM);
        $title      = $this->getStoredArticle($articleId)['title'];
        $this->loginBrowserAs(User::ID_TESTER);

        // the same title, however it's written
        $this->assertSame(
            static::getArticle($articleId)->getUrl(), $this->submit($this->openTheForm(), mb_strtoupper($title), ArticleFormat::ARTICLE)
        );
        $this->assertSame([$articleId], $this->findCreated('article'));
        $this->assertSame([User::ID_SYSTEM], $this->getLinkedIds('article_author', 'user_id', $articleId));
    }


    public function testASaveThatTakesAnotherArticlesTitleStoresNothing() : void
    {
        $takenId    = $this->createDraft();
        $articleId  = $this->createDraft();
        $before     = $this->getStoredArticle($articleId);
        $this->loginBrowserAs(User::ID_TESTER);

        $response =
            $this->call('POST', 'app_editor_article_update', ['articleId' => $articleId], [
                'title' => $this->getStoredArticle($takenId)['title'], 'body' => '<p>Un altro testo</p>'
            ]);

        $this->assertRefused(Response::HTTP_CONFLICT, 'esiste già un articolo con questo titolo', $response);
        $this->assertStringContainsString($this->generateUrl('app_article_shorturl', ['id' => $takenId]) . '"', (string)$response->getContent());
        $this->assertSame($before, $this->getStoredArticle($articleId));
    }


    public function testAVisitorIsAskedToLogInAndCreatesNothing() : void
    {
        $page = $this->browse('/scrivi');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $page->filter('form[action="/scrivi/salva"]'));

        $response =
            $this->call('POST', 'app_article_new_submit', [], [
                ArticleNewController::TITLE_FIELD_NAME  => $this->buildTitle(),
                ArticleNewController::FORMAT_FIELD_NAME => ArticleFormat::ARTICLE->value
            ]);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame([], $this->findCreated('article'));
    }


    private function openTheForm() : Form
    {
        $page = static::$client->request('GET', '/scrivi');
        $this->assertResponseIsSuccessful();
        return $page->filter('form[action="/scrivi/salva"]')->form();
    }


    /** the address the browser is sent to */
    private function submit(Form $form, string $title, ArticleFormat $format, array $arrMoreFields = []) : string
    {
        // the title's field is disabled until its JavaScript has seen a search: a Form would leave it out
        static::$client->request('POST', $form->getUri(), [
            ArticleNewController::TITLE_FIELD_NAME  => $title,
            ArticleNewController::FORMAT_FIELD_NAME => $format->value
        ] + $arrMoreFields + $form->getPhpValues());

        $this->assertResponseRedirects();
        return (string)static::$client->getResponse()->headers->get('Location');
    }


    private function getStoredArticle(int $articleId) : array
    {
        $arrArticle = $this->getConnection()->fetchAssociative("SELECT title, body, updated_at FROM article WHERE id = ?", [$articleId]);
        $this->assertIsArray($arrArticle);
        return $arrArticle;
    }
}
