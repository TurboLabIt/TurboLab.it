<?php
namespace App\Tests\Forum;

use App\Entity\PhpBB\Forum;
use App\Entity\PhpBB\Topic as TopicEntity;
use App\Security\phpBBCookiesAuthenticator;
use App\Service\PhpBB\Topic;
use App\Service\User;
use App\Tests\BaseT;
use Doctrine\DBAL\Connection;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;


/**
 * What our own phpBB extensions put on the forum's pages, for a guest and for a member: images over https
 * (httpsonimg), the links to the unread posts and to one's own topics (unreadpostslink), the green bug under a post
 * (forumintegration).
 *
 * phpBB isn't Symfony's: real requests, through nginx. The topic is the test's own, the member is the tester with a
 * session made here: both are deleted in tearDown()
 */
class ForumPagesForReadersTest extends BaseT
{
    // a browser's: phpBB takes any other client for a bot
    private const string USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0';

    private ?Topic $topic       = null;
    private int $replyId        = 0;
    private ?string $sessionId  = null;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        try {
            $this->fetchPage('robots.txt');
        } catch(TransportExceptionInterface $ex) {
            $this->markTestSkipped("The site doesn't answer: " . $ex->getMessage());
        }
    }


    public function testTheImagesOfAKnownHostGoOverHttps() : void
    {
        // as phpBB stores [img]…[/img]
        $image = fn(string $url) => '<IMG src="' . $url . '"><s>[img]</s>' . $url . '<e>[/img]</e></IMG>';

        $this->createTopicWithAReply(
            '<r>Perché così &amp; colà? ' . $image('http://i.imgur.com/tli-test.png') . ' ' . $image('http://example.com/tli-test.png') . '</r>'
        );

        $post = $this->fetchPage( $this->getTopicPath() )->filter('#p' . $this->replyId . ' .content');

        $this->assertSame(
            // a host that isn't known to have https keeps its address: over https the image could be missing
            ['https://i.imgur.com/tli-test.png', 'http://example.com/tli-test.png'],
            $post->filter('img.postimage')->extract(['src'])
        );

        // the extension rewrites the whole post: the text comes out of it as it was
        $this->assertStringContainsString('Perché così & colà?', $post->text());
    }


    public function testTheGreenBugIsForMembersOnlyAndOnlyUnderTheReplies() : void
    {
        $this->createTopicWithAReply('<t>Risposta di prova</t>');

        // the first post of a comments topic is the article: no bug there
        $this->assertSame([(string)$this->replyId], $this->findGreenBugs( $this->fetchPageAsMember( $this->getTopicPath() ) ));
        $this->assertSame([], $this->findGreenBugs( $this->fetchPage( $this->getTopicPath() ) ));
    }


    public function testAMemberHasTheLinksToTheUnreadPostsAndToMarkThemRead() : void
    {
        $member     = $this->fetchPageAsMember('forum/');
        $unread     = '#nav-breadcrumbs a[href*="search_id=unreadposts"]';
        $markRead   = '#nav-breadcrumbs a[href*="mark=forums"][href*="hash="]';

        $this->assertCount(1, $member->filter($unread));
        $this->assertCount(1, $member->filter($markRead));

        $guest = $this->fetchPage('forum/');
        $this->assertCount(0, $guest->filter($unread));
        $this->assertCount(0, $guest->filter($markRead));
    }


    public function testAMembersOwnTopicsAreAPageOfTheirOwn() : void
    {
        // the menu links it...
        $path = $this->fetchPageAsMember('forum/')->filter('.tli-own-topics a')->attr('href');
        $this->assertStringContainsString('search_id=egosearch', (string)$path);
        $this->assertStringContainsString('sf=firstpost', (string)$path);

        // ...and the page says what it lists: the tester's topics, not every post of theirs
        $page = $this->fetchPageAsMember('forum/search.php?search_id=egosearch&sf=firstpost');
        $this->assertSame('I tuoi argomenti', $page->filter('#nav-breadcrumbs .crumb')->last()->text());
        $this->assertStringContainsString('I tuoi argomenti', $page->filter('h2.searchresults-title')->text());

        $page = $this->fetchPageAsMember('forum/search.php?search_id=egosearch');
        $this->assertStringNotContainsString('I tuoi argomenti', $page->filter('#nav-breadcrumbs .crumb')->last()->text());
    }


    #[\Override]
    protected function tearDown() : void
    {
        if( $this->sessionId !== null ) {
            $this->getConnection()->delete($this->getForumTable('sessions'), ['session_id' => $this->sessionId]);
            $this->sessionId = null;
        }

        $this->topic?->delete();
        $this->topic = null;

        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    private function createTopicWithAReply(string $replyText) : void
    {
        $topicEntity =
            static::getEntityManager()->getRepository(TopicEntity::class)
                ->insertNewRow( uniqid('tli-test-forum-pages-'), 'Articolo di prova', Forum::ID_COMMENTS );

        $this->topic = static::getFactory()->createTopic($topicEntity);

        // post_postcount = 0: deleting the topic must not lower the tester's post count
        $connection = $this->getConnection();
        $connection->executeStatement(
            "INSERT INTO " . $this->getForumTable('posts') . " SET
                topic_id = :topicId, forum_id = :forumId, poster_id = :posterId, poster_ip = '127.0.0.1',
                post_time = UNIX_TIMESTAMP() + 1, post_subject = 'Re: prova', post_text = :text, post_postcount = 0,
                post_visibility = " . TopicEntity::ITEM_APPROVED, [
                    'topicId'   => $this->topic->getId(),
                    'forumId'   => Forum::ID_COMMENTS,
                    'posterId'  => User::ID_TESTER,
                    'text'      => $replyText
                ]
        );

        $this->replyId = (int)$connection->lastInsertId();
        $connection->update(
            $this->getForumTable('topics'),
            ['topic_posts_approved' => 2, 'topic_last_post_id' => $this->replyId], ['topic_id' => $this->topic->getId()]
        );
    }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }

    private function getForumTable(string $name) : string { return $_ENV['APP_FORUM_DB_NAME'] . ".phpbb_$name"; }

    private function getTopicPath() : string { return 'forum/viewtopic.php?t=' . $this->topic->getId(); }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🔎 the pages ***">
    /** @return string[] the posts it can open an issue from */
    private function findGreenBugs(Crawler $page) : array
    {
        return $page->filter('a.tli-open-issue-modal')->extract(['data-post-id']);
    }


    private function fetchPageAsMember(string $path) : Crawler
    {
        if( $this->sessionId === null ) {

            // phpBB compares the session's browser with the User-Agent of every request
            $this->sessionId = bin2hex(random_bytes(16));
            $this->getConnection()->executeStatement(
                "INSERT INTO " . $this->getForumTable('sessions') . "
                    (session_id, session_user_id, session_last_visit, session_start, session_time,
                     session_ip, session_browser, session_forwarded_for, session_page, session_autologin)
                VALUES (?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), '127.0.0.1', ?, '', 'index.php', 0)",
                [$this->sessionId, User::ID_TESTER, self::USER_AGENT]
            );
        }

        $basename = phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB;
        return $this->fetchPage($path, $basename . 'u=' . User::ID_TESTER . '; ' . $basename . 'sid=' . $this->sessionId);
    }


    private function fetchPage(string $path, string $cookies = '') : Crawler
    {
        $url = $this->generateUrl() . $path;

        $response =
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 20])
                ->request('GET', $url, ['headers' => array_filter(['User-Agent' => self::USER_AGENT, 'Cookie' => $cookies])]);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), $url);
        return new Crawler($response->getContent(), $url);
    }
    //</editor-fold>
}
