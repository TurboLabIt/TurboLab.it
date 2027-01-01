<?php
namespace App\Tests\Editor;

use App\Service\User;
use Symfony\Component\HttpFoundation\Response;


/**
 * The Downloads of the article editor, as its window calls them (files-edit.js, download-source.js). A Download belongs
 * to who created it, whatever article links it: another author can use it in their own articles, never change it for
 * everyone. Its address stays the same when its source changes, and the same source never makes a second Download.
 */
class DownloadEndpointsTest extends EditorEndpointBaseT
{
    protected const string TITLE_PREFIX = 'tli-test-download-endpoints-';


    public function testANewSourceReachesEveryArticleThatUsesTheDownload() : void
    {
        $firstArticleId     = $this->createDraft();
        $secondArticleId    = $this->createDraft(User::ID_SYSTEM);
        $firstUrl           = $this->buildUrl();
        $secondUrl          = $this->buildUrl();

        $this->loginBrowserAs(User::ID_TESTER);
        $fileId = $this->create($firstArticleId, $firstUrl);
        $this->assertDownloadRedirectsTo($firstUrl, $fileId);

        // the staff adds the same address to another article: no second Download. The tracking parameters don't count
        $this->loginBrowserAs(User::ID_DEFAULT_ADMIN);
        $this->assertSame($fileId, $this->create($secondArticleId, "$firstUrl?utm_source=newsletter"));
        $this->assertSame([$fileId], $this->findCreated('file'));

        $this->loginBrowserAs(User::ID_TESTER);
        $this->callOk('POST', 'app_file_edit-replace', ['fileId' => $fileId, 'articleId' => $firstArticleId], ['url' => $secondUrl]);

        $this->assertDownloadRedirectsTo($secondUrl, $fileId);
        foreach([$firstArticleId, $secondArticleId] as $articleId) {
            $this->assertSame([$fileId], $this->getLinkedIds('article_file', 'file_id', $articleId));
        }
    }


    public function testAnotherAuthorNeverChangesTheDownload() : void
    {
        $url = $this->buildUrl();
        $this->loginBrowserAs(User::ID_TESTER);
        $fileId = $this->create($this->createDraft(), $url);
        $title  = $this->getStoredTitle($fileId);

        // the author of an article of their own, where the Download could go
        $strangerId = $this->findRegisteredUserId();
        $articleId  = $this->createDraft($strangerId);
        $this->loginBrowserAs($strangerId);

        $arrUrlParams   = ['fileId' => $fileId, 'articleId' => $articleId];
        $arrResponses   = [
            'replace'   => $this->call('POST', 'app_file_edit-replace', $arrUrlParams, ['url' => $this->buildUrl()]),
            'update'    => $this->call('POST', 'app_editor_file_update', $arrUrlParams, ['title' => $this->buildTitle(), 'format' => 'exe']),
            'window'    => $this->call('GET', 'app_file_edit-get_modal', $arrUrlParams)
        ];

        foreach($arrResponses as $what => $response) {
            $this->assertRefused(Response::HTTP_FORBIDDEN, 'Non hai i permessi per modificare questo file', $response, $what);
        }

        $this->assertSame($title, $this->getStoredTitle($fileId));
        $this->loginBrowserAs(User::ID_TESTER);
        $this->assertDownloadRedirectsTo($url, $fileId);
    }


    public function testATitleAlreadyTakenMakesNoSecondDownload() : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs(User::ID_TESTER);
        $fileId = $this->create($articleId, $this->buildUrl());

        $response =
            $this->call('POST', 'app_file_edit-create_from_url', ['articleId' => $articleId], [
                'url' => $this->buildUrl(), 'title' => $this->getStoredTitle($fileId), 'format' => 'zip'
            ]);

        $this->assertRefused(Response::HTTP_CONFLICT, 'esiste già un file con questo titolo', $response);
        $this->assertSame([$fileId], $this->findCreated('file'));
    }


    // "Prima si cerca, poi si crea": the browser sends the hash of the file the author has chosen
    public function testTheFileAboutToBeUploadedIsFoundByItsContent() : void
    {
        $articleId  = $this->createDraft();
        $content    = uniqid('contenuto ');
        $this->loginBrowserAs(User::ID_TESTER);

        $this->assertSame(0, $this->lookup($articleId, $content)->matchesNum);

        $title = $this->buildTitle();
        $this->callOk(
            'POST', 'app_file_edit-upload_from_modal', ['articleId' => $articleId], ['title' => $title],
            ['files' => [$this->buildTextUpload($content)]]
        );

        $found = $this->lookup($articleId, $content);
        $this->assertSame(1, $found->matchesNum);
        $this->assertStringContainsString($title, $found->matchesHtml);

        // this lookup is only for who can edit the article
        $this->loginBrowserAs( $this->findRegisteredUserId() );
        $this->assertRefused(
            Response::HTTP_FORBIDDEN, 'Non hai i permessi per modificare questo articolo',
            $this->call('GET', 'app_file_edit-lookup', ['articleId' => $articleId, 'hash' => md5($content)])
        );
    }


    private function buildUrl() : string { return 'https://example.com/' . $this->buildTitle() . '.zip'; }


    private function create(int $articleId, string $url) : int
    {
        $answer =
            $this->callOk('POST', 'app_file_edit-create_from_url', ['articleId' => $articleId], [
                'url' => $url, 'title' => $this->buildTitle(), 'format' => 'zip'
            ]);

        return json_decode($answer)->id;
    }


    private function lookup(int $articleId, string $content) : object
    {
        return json_decode( $this->callOk('GET', 'app_file_edit-lookup', ['articleId' => $articleId, 'hash' => md5($content)]) );
    }


    private function getStoredTitle(int $fileId) : string
    {
        return (string)$this->getConnection()->fetchOne("SELECT title FROM file WHERE id = ?", [$fileId]);
    }


    private function assertDownloadRedirectsTo(string $expectedUrl, int $fileId) : void
    {
        $response = $this->call('GET', 'app_file', ['fileId' => $fileId]);
        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        $this->assertSame($expectedUrl, $response->headers->get('Location'));
    }
}
