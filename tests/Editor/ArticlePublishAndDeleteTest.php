<?php
namespace App\Tests\Editor;

use App\Entity\PhpBB\Forum;
use App\Enum\ArticleFormat;
use App\Enum\CommentsTopicNeedsUpdate;
use App\Enum\PublishingStatus;
use App\Service\User;
use DateTimeImmutable;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;


/**
 * The two ends of an article's life, as the staff and its author live them. An administrator publishes it: everyone
 * reads it, its authors get an e-mail that says when it goes out, the comments topic opens on the forum. An
 * administrator, and nobody else, deletes it: the topic goes with it, unless somebody has replied; the Downloads stay.
 *
 * The clock is in a year of the test's own: no real article is scheduled there, and no list of the latest ones shows
 * an article so far ahead. The cron that rewrites the comments topics leaves these alone (CommentsTopicNeedsUpdate::NEVER)
 */
class ArticlePublishAndDeleteTest extends EditorEndpointBaseT
{
    use ClockSensitiveTrait;

    protected const string TITLE_PREFIX = 'tli-test-publish-delete-';

    // a Wednesday
    private const string NOW = '2043-06-10 10:00:00';


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();
        $this->skipIfTheForumIsDown();
        static::mockTime( new DateTimeImmutable(self::NOW) );
    }


    public function testPublishingShowsTheArticleTellsItsAuthorsAndOpensTheComments() : void
    {
        $articleId  = $this->createDraftWithoutCron();
        $articleUrl = static::getArticle($articleId)->getUrl();

        $this->browse($articleUrl);
        $this->assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);

        $this->loginBrowserAs(User::ID_DEFAULT_ADMIN);
        $message = $this->changeStatus($articleId, PublishingStatus::PUBLISHED);

        $this->assertSame(
            ['publishing_status' => PublishingStatus::PUBLISHED->value, 'published_at' => self::NOW],
            $this->getStoredArticle($articleId, 'publishing_status, published_at')
        );

        // the e-mail
        $email = $this->getTheOnlyEmail([User::ID_TESTER], User::ID_DEFAULT_ADMIN);
        $this->assertStringContainsString('📨 Email di notifica inviata a ', $message);

        $title = $this->getStoredArticle($articleId, 'title')['title'];
        $this->assertStringEndsWith("Articolo pubblicato! $title", $email->getSubject());

        $html = (string)$email->getHtmlBody();
        $this->assertStringContainsString($title, $html);
        $this->assertStringContainsString($this->generateUrl('app_article_shorturl', ['id' => $articleId]), $html);
        $this->assertStringContainsString('mercoledì 10 giugno 2043, ore 10:00', $html);

        // the comments
        $topic = $this->getCommentsTopic($articleId);
        $this->assertSame(Forum::ID_COMMENTS, (int)$topic['forum_id']);
        $this->assertStringContainsString($title, $topic['topic_title']);

        // the page, for a visitor
        $page = $this->browse($articleUrl);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($title, $page->filter('h1')->text());
    }


    // the tester is a new user: their comments topic waits for the publication (issue #126)
    public function testAnArticleMarkedReadyWaitsForAnAdministrator() : void
    {
        $articleId = $this->createDraftWithoutCron();
        $this->loginBrowserAs(User::ID_TESTER);

        $this->changeStatus($articleId, PublishingStatus::READY_FOR_REVIEW);

        $this->assertSame([], static::getMailerMessages());
        $this->assertSame(
            [
                'publishing_status' => PublishingStatus::READY_FOR_REVIEW->value, 'published_at' => null,
                'comments_topic_id' => null
            ],
            $this->getStoredArticle($articleId, 'publishing_status, published_at, comments_topic_id')
        );
    }


    // the staff's news don't wait: marked ready, they go out in the first free slot
    public function testANewsAnEditorMarksReadyIsPublished() : void
    {
        $articleId = $this->createDraftWithoutCron();
        $this->loginBrowserAs(User::ID_TESTER);
        $this->callOk(
            'POST', 'app_editor_article_change-format', ['articleId' => $articleId, 'format' => ArticleFormat::NEWS->value]
        );

        $editorId = $this->findEditorId();
        $this->loginBrowserAs($editorId);
        $this->changeStatus($articleId, PublishingStatus::READY_FOR_REVIEW);

        $this->getTheOnlyEmail([User::ID_TESTER], $editorId);
        $this->assertSame(
            ['publishing_status' => PublishingStatus::PUBLISHED->value, 'published_at' => self::NOW],
            $this->getStoredArticle($articleId, 'publishing_status, published_at')
        );
    }


    public function testOnlyAnAdministratorDeletesAnArticle() : void
    {
        $articleId = $this->createDraftWithoutCron();

        foreach(['its author' => User::ID_TESTER, 'an editor' => $this->findEditorId()] as $who => $userId) {

            $this->loginBrowserAs($userId);
            $this->assertRefused(
                Response::HTTP_FORBIDDEN, 'Non hai i permessi per eliminare questo articolo', $this->deleteArticle($articleId), $who
            );
        }

        $this->browse('/');
        $this->assertRefused(
            Response::HTTP_FORBIDDEN, 'Per accedere a questa risorsa devi eseguire login', $this->deleteArticle($articleId), 'a visitor'
        );

        $this->assertTrue($this->isStored('article', $articleId));
    }


    public function testDeletingAnArticleDeletesTheTopicNobodyRepliedTo() : void
    {
        $articleId = $this->createDraftWithoutCron();
        $this->loginBrowserAs(User::ID_DEFAULT_ADMIN);
        $this->changeStatus($articleId, PublishingStatus::PUBLISHED);
        $topicId = (int)$this->getCommentsTopic($articleId)['topic_id'];

        $response = $this->deleteArticle($articleId);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string)$response->getContent());
        $this->assertStringContainsString('Articolo eliminato correttamente', json_decode((string)$response->getContent())->message);
        $this->assertFalse($this->isStored('article', $articleId));
        $this->assertSame([], $this->getLinkedIds('article_author', 'user_id', $articleId));
        $this->assertFalse($this->isTopicStored($topicId));
    }


    // other articles may use it, and its address may be anywhere
    public function testDeletingAnArticleLeavesItsDownloads() : void
    {
        $articleId = $this->createDraftWithoutCron();
        $this->loginBrowserAs(User::ID_TESTER);

        $content = uniqid('contenuto ');
        $this->callOk(
            'POST', 'app_file_edit-upload_from_modal', ['articleId' => $articleId], ['title' => $this->buildTitle()],
            ['files' => [$this->buildTextUpload($content)]]
        );
        $arrFileIds = $this->findCreated('file');
        $this->assertSame($arrFileIds, $this->getLinkedIds('article_file', 'file_id', $articleId));

        $this->loginBrowserAs(User::ID_DEFAULT_ADMIN);
        $this->assertSame(Response::HTTP_OK, $this->deleteArticle($articleId)->getStatusCode());

        $this->assertSame([], $this->getLinkedIds('article_file', 'file_id', $articleId));
        $this->assertSame($content, $this->callOk('GET', 'app_file', ['fileId' => $arrFileIds[0]]));
    }


    // the readers' words outlive the article: the administrator is told to look at them
    public function testDeletingAnArticleKeepsTheRepliesToIt() : void
    {
        $articleId = $this->createDraftWithoutCron();
        $this->loginBrowserAs(User::ID_DEFAULT_ADMIN);
        $this->changeStatus($articleId, PublishingStatus::PUBLISHED);
        $topicId = (int)$this->getCommentsTopic($articleId)['topic_id'];

        // the article's own post and a reader's. An old topic: no list of the latest ones shows it meanwhile
        $this->getConnection()->executeStatement(
            "UPDATE " . $this->forumTable('topics') . " SET topic_posts_approved = 2, topic_last_post_time = 1 WHERE topic_id = ?",
            [$topicId]
        );

        $response = $this->deleteArticle($articleId);

        $this->assertStringContainsString('contiene 1 risposta, e quindi non è stato eliminato', (string)$response->getContent());
        $this->assertFalse($this->isStored('article', $articleId));
        $this->assertTrue($this->isTopicStored($topicId));
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 Requests and what is stored ***">
    private function changeStatus(int $articleId, PublishingStatus $status) : string
    {
        $answer =
            $this->callOk('POST', 'app_editor_article_set-publishing-status', ['articleId' => $articleId], ['status' => $status->value]);

        return json_decode($answer)->message;
    }


    private function deleteArticle(int $articleId) : Response
    {
        return $this->call('POST', 'app_editor_article_delete', ['articleId' => $articleId]);
    }


    private function createDraftWithoutCron() : int
    {
        $articleId = $this->createDraft();

        $this->getConnection()->executeStatement(
            "UPDATE article SET comments_topic_needs_update = ? WHERE id = ?", [CommentsTopicNeedsUpdate::NEVER->value, $articleId]
        );

        return $articleId;
    }


    private function getStoredArticle(int $articleId, string $columns) : array
    {
        $arrArticle = $this->getConnection()->fetchAssociative("SELECT $columns FROM article WHERE id = ?", [$articleId]);
        $this->assertIsArray($arrArticle);
        return $arrArticle;
    }


    private function getCommentsTopic(int $articleId) : array
    {
        $arrTopic =
            $this->getConnection()->fetchAssociative("
                SELECT topics.topic_id, topics.forum_id, topics.topic_title FROM article
                INNER JOIN " . $this->forumTable('topics') . " AS topics ON topics.topic_id = article.comments_topic_id
                WHERE article.id = ?
            ", [$articleId]);

        $this->assertIsArray($arrTopic, "Article $articleId has no comments topic");
        return $arrTopic;
    }


    private function isTopicStored(int $topicId) : bool
    {
        return (bool)$this->getConnection()->fetchOne(
            "SELECT COUNT(1) FROM " . $this->forumTable('topics') . " WHERE topic_id = ?", [$topicId]
        );
    }


    // phpBB deletes the topics, on a page only nginx reaches (Topic::delete()): without it, none could be cleaned up
    private function skipIfTheForumIsDown() : void
    {
        try {
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 10])
                ->request('HEAD', $this->generateUrl('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL) . 'forum/')->getStatusCode();

        } catch(TransportExceptionInterface $ex) {
            $this->markTestSkipped("The forum doesn't answer from this host: " . $ex->getMessage());
        }
    }


    #[\Override]
    protected function tearDown() : void
    {
        // phpBB stores the quotes encoded
        $arrTopicIds =
            $this->getConnection()->fetchFirstColumn(
                "SELECT topic_id FROM " . $this->forumTable('topics') . " WHERE forum_id = ? AND topic_title LIKE ?",
                [Forum::ID_COMMENTS, 'Commenti a &quot;' . self::TITLE_PREFIX . '%']
            );

        parent::tearDown();

        foreach($arrTopicIds as $topicId) {
            static::getFactory()->createTopic()->load((int)$topicId)->delete();
        }

        static::ensureKernelShutdown();
    }
    //</editor-fold>
}
