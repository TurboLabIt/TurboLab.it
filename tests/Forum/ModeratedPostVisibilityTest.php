<?php
namespace App\Tests\Forum;

use App\Entity\PhpBB\Forum;
use App\Entity\PhpBB\Topic as TopicEntity;
use App\Service\Cms\Article;
use App\Service\GoogleAnalytics;
use App\Service\PhpBB\Topic;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

use function Symfony\Component\Clock\now;


/**
 * phpBB writes post_delete_time and topic_delete_time at every visibility change, approval included: a post that came
 * out of the moderation queue, as a new user's first ones do, is approved and has that date. Our queries also asked
 * for a delete_time of 0, so the green bug answered "Il post non esiste", /statistiche didn't count the post, and a
 * topic deleted and then restored lost its comments and its place on the homepage. The visibility alone tells what is
 * deleted.
 *
 * The topic and its reply are made here, and deleted in tearDown(). Google Analytics is a fake: nothing reaches it
 */
class ModeratedPostVisibilityTest extends BaseT
{
    use ClockSensitiveTrait;

    // phpBB's item visibility (public/forum/includes/constants.php)
    private const int ITEM_DELETED = 2;

    // far from every real post: the figures of this day are the reply's only
    private const string REPLY_DAY = '2036-03-10';

    private ?Topic $topic   = null;
    private int $replyId    = 0;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        // the comments, the green bug's edit and the deletion of the topic go through nginx and phpBB
        try {
            $this->requestTheSite('robots.txt')->getStatusCode();
        } catch(TransportExceptionInterface $ex) {
            $this->markTestSkipped("The site doesn't answer: " . $ex->getMessage());
        }

        $this->createTopicWithAReply();
    }


    public function testTheGreenBugWorksOnAnApprovedPost() : void
    {
        $this->setReplyVisibility(TopicEntity::ITEM_APPROVED);
        $response = $this->clickTheGreenBug();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string)$response->getContent());
        $this->assertStringContainsString('p=' . $this->replyId, (string)$response->getContent());

        // GitHub's answer is made up off production; the link in the post is real
        $this->assertStringContainsString('00-test', (string)$this->fetchReplyColumn('post_text'));
    }


    public function testTheGreenBugDoesNotFindADeletedPost() : void
    {
        $this->setReplyVisibility(self::ITEM_DELETED);
        $response = $this->clickTheGreenBug();

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertStringContainsString('Il post non esiste', (string)$response->getContent());
        $this->assertStringNotContainsString('00-test', (string)$this->fetchReplyColumn('post_text'));
    }


    public function testTheStatsCountTheApprovedPostsOnly() : void
    {
        $this->setReplyVisibility(TopicEntity::ITEM_APPROVED);
        $arrStats = $this->fetchStatsOfTheReplyWeek();
        $this->assertSame(1, $arrStats['postsOfTheDay'], "An approved post must be counted, whatever its delete_time");
        $this->assertSame([User::ID_TESTER], $arrStats['topPosters']);

        $this->setReplyVisibility(self::ITEM_DELETED);
        $arrStats = $this->fetchStatsOfTheReplyWeek();
        $this->assertSame(0, $arrStats['postsOfTheDay']);
        $this->assertSame([], $arrStats['topPosters']);
    }


    public function testARestoredTopicShowsItsCommentsAndIsOnTheHomepage() : void
    {
        $this->setReplyVisibility(TopicEntity::ITEM_APPROVED);
        $this->setTopicVisibility(TopicEntity::ITEM_APPROVED);

        $response = $this->requestTheSite( 'ajax/commenti/' . $this->topic->getId() );
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent(false));
        $this->assertStringContainsString('mode=quote&p=' . $this->replyId . '"', $response->getContent());

        $this->assertCount(1, $this->findOnTheHomepage(), "An approved topic must be listed, whatever its delete_time");
    }


    public function testADeletedTopicDoesNot() : void
    {
        $this->setReplyVisibility(TopicEntity::ITEM_APPROVED);
        $this->setTopicVisibility(self::ITEM_DELETED);

        $response = $this->requestTheSite( 'ajax/commenti/' . $this->topic->getId() );
        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertStringContainsString('non trovato', $response->getContent(false));

        $this->assertCount(0, $this->findOnTheHomepage());
    }


    #[\Override]
    protected function tearDown() : void
    {
        if( $this->topic !== null ) {

            $connection = static::getEntityManager()->getConnection();
            $connection->delete('bug', ['post_id' => $this->replyId]);
            $connection->delete('visit', ['user_id' => User::ID_TESTER, 'article_id' => Article::ID_ISSUE_REPORT]);

            $this->topic->delete();
            $this->topic = null;
        }

        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    private function createTopicWithAReply() : void
    {
        $topicEntity =
            static::getEntityManager()->getRepository(TopicEntity::class)
                ->insertNewRow( uniqid('tli-test-moderated-post-'), 'Post di prova', Forum::ID_COMMENTS );

        $this->topic = static::getFactory()->createTopic($topicEntity);

        // post_postcount = 0: deleting the topic must not lower the tester's post count
        $connection = static::getEntityManager()->getConnection();
        $connection->executeStatement(
            "INSERT INTO " . $this->getForumTable('posts') . " SET
                topic_id = :topicId, forum_id = :forumId, poster_id = :posterId, poster_ip = '127.0.0.1',
                post_time = :postTime, post_subject = 'Re: prova', post_text = 'Risposta di prova', post_postcount = 0", [
                    'topicId'   => $this->topic->getId(),
                    'forumId'   => Forum::ID_COMMENTS,
                    'posterId'  => User::ID_TESTER,
                    'postTime'  => new DateTimeImmutable(self::REPLY_DAY . ' 12:00:00')->getTimestamp()
                ]
        );

        $this->replyId = (int)$connection->lastInsertId();
    }


    // what phpBB's set_post_visibility() writes, whatever the new visibility is
    private function setReplyVisibility(int $visibility) : void
    {
        static::getEntityManager()->getConnection()->update($this->getForumTable('posts'), [
            'post_visibility'   => $visibility,
            'post_delete_time'  => now()->getTimestamp(),
            'post_delete_user'  => User::ID_DEFAULT_ADMIN
        ], ['post_id' => $this->replyId]);
    }


    // the same, by set_topic_visibility(). The homepage lists a comments topic when it has a reply
    private function setTopicVisibility(int $visibility) : void
    {
        static::getEntityManager()->getConnection()->update($this->getForumTable('topics'), [
            'topic_visibility'      => $visibility,
            'topic_delete_time'     => now()->getTimestamp(),
            'topic_delete_user'     => User::ID_DEFAULT_ADMIN,
            'topic_posts_approved'  => 2
        ], ['topic_id' => $this->topic->getId()]);
    }


    private function fetchReplyColumn(string $column) : mixed
    {
        return
            static::getEntityManager()->getConnection()
                ->fetchOne("SELECT $column FROM " . $this->getForumTable('posts') . " WHERE post_id = ?", [$this->replyId]);
    }


    private function getForumTable(string $name) : string { return $_ENV['APP_FORUM_DB_NAME'] . ".phpbb_$name"; }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🔎 what the site answers ***">
    // the tester, who has just read the guide, as the green bug wants
    private function clickTheGreenBug() : Response
    {
        $this->loginBrowserAs(User::ID_TESTER);

        $connection = static::getEntityManager()->getConnection();
        $connection->delete('visit', ['user_id' => User::ID_TESTER, 'article_id' => Article::ID_ISSUE_REPORT]);
        $connection->executeStatement(
            "INSERT INTO visit (article_id, user_id, ip_address, created_at, updated_at) VALUES (?, ?, '127.0.0.1', NOW(), NOW())",
            [Article::ID_ISSUE_REPORT, User::ID_TESTER]
        );

        static::$client->request(Request::METHOD_POST, '/forum-integration/ajax/new-issue', ['postId' => $this->replyId]);
        return static::$client->getResponse();
    }


    /** the statistics read on the day after the reply's */
    private function fetchStatsOfTheReplyWeek() : array
    {
        if( !static::getService(GoogleAnalytics::class)->isConfigured() ) {
            $this->markTestSkipped('GoogleAnalytics not configured for the test environment.');
        }

        // a kernel of its own, whose Google answers that nobody visited the site
        $this->loginBrowserAs(User::ID_TESTER);
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient(
            fn(string $method, string $url) => new MockResponse(
                $url === GoogleAnalytics::OAUTH_TOKEN_URL ? '{"access_token": "the-access-token"}' : '{"rows": []}'
            )
        ));

        static::mockTime( new DateTimeImmutable(self::REPLY_DAY . ' 09:00:00 +1 day') );
        static::$client->request(Request::METHOD_GET, '/ajax/statistiche?days=7');
        static::mockTime(false);

        $this->assertResponseIsSuccessful();
        $arrStats = json_decode((string)static::$client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return [
            'postsOfTheDay' => array_column($arrStats['forumPosts'], 'current', 'date')[self::REPLY_DAY],
            'topPosters'    => array_column($arrStats['topPosters'], 'userId')
        ];
    }


    private function findOnTheHomepage() : Crawler
    {
        return $this->fetchDomNode( $this->generateUrl(), 'a[href*="viewtopic.php?t=' . $this->topic->getId() . '"]' );
    }


    private function requestTheSite(string $path) : ResponseInterface
    {
        return
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 10])
                ->request('GET', $this->generateUrl() . $path);
    }
    //</editor-fold>
}
