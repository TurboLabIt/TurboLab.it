<?php
namespace App\Tests\Editor;

use App\Service\Cms\Tag;
use App\Service\User;
use Symfony\Component\HttpFoundation\Response;


/**
 * The "Modifica autori" and "Modifica tag" windows, as their JavaScript calls them (article-edit-authors.js,
 * article-edit-tags.js): only the authors and the staff change an article's authors, who may then edit it, or no longer;
 * everyone involved but who did it gets the e-mail. The tags in the answer are the ones the page shows at once.
 *
 * What the e-mail says in each case is in ArticleChangeAuthorsEmailTest, the replaced tags in TagReplacementTest
 */
class ArticleAuthorsAndTagsTest extends EditorEndpointBaseT
{
    protected const string TITLE_PREFIX = 'tli-test-authors-tags-';


    public function testAnAuthorAddsAnotherWhoCanThenEditTheArticle() : void
    {
        $articleId  = $this->createDraft();
        $editUrl    = $this->generateUrl('app_article_edit_authors_get-modal', ['articleId' => $articleId]);
        $newAuthor  = $this->findRegisteredUserId();

        $this->loginBrowserAs($newAuthor);
        static::$client->request('GET', $editUrl);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->loginBrowserAs(User::ID_TESTER);
        $message = json_decode( $this->saveAuthors($articleId, [User::ID_TESTER, $newAuthor]) )->message;

        $this->assertStringContainsString('Autori salvati. 📨 Email di notifica inviata a ', $message);
        $this->getTheOnlyEmail([$newAuthor], User::ID_TESTER);
        $this->assertEqualsCanonicalizing([User::ID_TESTER, $newAuthor], $this->getAuthorIds($articleId));

        $this->loginBrowserAs($newAuthor);
        static::$client->request('GET', $editUrl);
        $this->assertResponseIsSuccessful();
    }


    public function testARemovedAuthorIsToldAndCanNoLongerEditTheArticle() : void
    {
        $articleId = $this->createDraft();

        $this->loginBrowserAs(User::ID_DEFAULT_ADMIN);
        $this->saveAuthors($articleId, [User::ID_SYSTEM]);

        $this->getTheOnlyEmail([User::ID_SYSTEM, User::ID_TESTER], User::ID_DEFAULT_ADMIN);
        $this->assertSame([User::ID_SYSTEM], $this->getAuthorIds($articleId));

        $this->loginBrowserAs(User::ID_TESTER);
        $this->assertRefused(
            Response::HTTP_FORBIDDEN, 'Non hai i permessi per modificare questo articolo',
            $this->call(
                'POST', 'app_editor_article_update', ['articleId' => $articleId],
                ['title' => $this->buildTitle(), 'body' => '<p>Testo</p>']
            )
        );
    }


    public function testNobodyMakesThemselvesTheAuthorOfSomebodyElsesArticle() : void
    {
        $articleId  = $this->createDraft();
        $stranger   = $this->findRegisteredUserId();
        $this->loginBrowserAs($stranger);

        $response = $this->call('POST', 'app_article_edit_authors_submit', ['articleId' => $articleId], ['authors' => [$stranger]]);

        $this->assertRefused(Response::HTTP_FORBIDDEN, 'Non hai i permessi per modificare questo articolo', $response);
        $this->assertSame([], static::getMailerMessages());
        $this->assertSame([User::ID_TESTER], $this->getAuthorIds($articleId));
    }


    // the window refuses to save it; an article without authors would be lost to who wrote it
    public function testAnArticleIsNeverLeftWithoutAuthors() : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs(User::ID_TESTER);

        foreach([[], ['authors' => ['']], ['authors' => [PHP_INT_MAX]]] as $arrData) {

            $response = $this->call('POST', 'app_article_edit_authors_submit', ['articleId' => $articleId], $arrData);
            $this->assertRefused(Response::HTTP_BAD_REQUEST, "L'articolo deve avere almeno 1 autore", $response);
        }

        $this->assertSame([User::ID_TESTER], $this->getAuthorIds($articleId));
    }


    // the ones chosen replace the ones the article had, and a title that is no tag yet makes a new one
    public function testTheChosenTagsReplaceTheOnesBefore() : void
    {
        $articleId      = $this->createDraft();
        $newTagTitle    = $this->buildTitle();
        $this->loginBrowserAs(User::ID_TESTER);

        $this->saveTags($articleId, [Tag::ID_WINDOWS => 'windows', Tag::ID_LINUX => 'linux']);
        $this->assertEqualsCanonicalizing([Tag::ID_WINDOWS, Tag::ID_LINUX], $this->getTagIds($articleId));

        $tagsHtml = json_decode( $this->saveTags($articleId, [Tag::ID_LINUX => 'linux', '' => $newTagTitle]) )->tags;

        $arrNewTagIds = $this->findCreated('tag');
        $this->assertCount(1, $arrNewTagIds);
        $this->assertEqualsCanonicalizing([Tag::ID_LINUX, ...$arrNewTagIds], $this->getTagIds($articleId));

        $this->assertStringContainsString($newTagTitle, $tagsHtml);
        $this->assertStringContainsString('linux', $tagsHtml);
        $this->assertStringNotContainsString('windows', $tagsHtml);
    }


    public function testNobodyChangesTheTagsOfSomebodyElsesArticle() : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs( $this->findRegisteredUserId() );

        $response =
            $this->call(
                'POST', 'app_article_edit_tags_submit', ['articleId' => $articleId],
                ['tags' => [['id' => '', 'title' => $this->buildTitle()]]]
            );

        $this->assertRefused(Response::HTTP_FORBIDDEN, 'Non hai i permessi per modificare questo articolo', $response);
        $this->assertSame([], $this->getTagIds($articleId));
        $this->assertSame([], $this->findCreated('tag'));
    }


    public function testTheWindowsFindUsersAndTagsForWhoIsLoggedIn() : void
    {
        $arrSearches = [
            ['app_article_edit_authors_autocomplete', ['username' => 'system'], 'data-author-id="' . User::ID_SYSTEM . '"'],
            ['app_article_edit_tags_autocomplete', ['tag' => 'windows'], 'data-tag-id="' . Tag::ID_WINDOWS . '"']
        ];

        foreach($arrSearches as [$route, $arrUrlParams, $expectedHtml]) {

            $this->browse('/');
            $this->assertRefused(
                Response::HTTP_FORBIDDEN, 'Per accedere a questa risorsa devi eseguire login', $this->call('GET', $route, $arrUrlParams), $route
            );

            $this->loginBrowserAs(User::ID_TESTER);
            $this->assertStringContainsString($expectedHtml, $this->callOk('GET', $route, $arrUrlParams));
        }
    }


    private function saveAuthors(int $articleId, array $arrAuthorIds) : string
    {
        return $this->callOk('POST', 'app_article_edit_authors_submit', ['articleId' => $articleId], ['authors' => $arrAuthorIds]);
    }


    // titles by tag ID, as the window sends them: a new tag has an empty ID
    private function saveTags(int $articleId, array $arrTitlesById) : string
    {
        $arrTags = [];
        foreach($arrTitlesById as $id => $title) {
            $arrTags[] = ['id' => $id, 'title' => $title];
        }

        return $this->callOk('POST', 'app_article_edit_tags_submit', ['articleId' => $articleId], ['tags' => $arrTags]);
    }


    private function getAuthorIds(int $articleId) : array { return $this->getLinkedIds('article_author', 'user_id', $articleId); }

    private function getTagIds(int $articleId) : array { return $this->getLinkedIds('article_tag', 'tag_id', $articleId); }
}
