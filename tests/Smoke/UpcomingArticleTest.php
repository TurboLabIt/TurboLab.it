<?php
namespace App\Tests\Smoke;

use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Security\phpBBCookiesAuthenticator;
use App\Service\Cms\Article;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function Symfony\Component\Clock\now;


/**
 * An article published with a date still ahead is live and indexable at once: the date only staggers what goes out on
 * the homepage and on social. Who can't edit the article doesn't see that date (Google's byline-date guidance: no
 * future dates): not in the meta strip, not in the structured data, not in its author's page, which lists it before its
 * date. Its author and the staff do see it on the page. The calendar is the exception: it shows it to everyone.
 *
 * The article is the tester's, published 20 days ahead, created for each test and deleted after it: the lists of the
 * latest articles leave it out, and the years the planner's and Christmas's tests set their clocks in are far from it.
 * Logged in through forged phpBB cookies, as in ArticleEditorMenusTest: a KernelBrowser login doesn't reach the
 * stateless firewall
 */
class UpcomingArticleTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX       = 'tli-test-upcoming-article-';
    private const string FAKE_PHPBB_RAW_KEY_PREFIX  = 'tli-test-upcoming-article-';

    private DateTimeImmutable $publishedAt;
    private Article $article;
    private array $arrForgedUserIds = [];


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        $this->publishedAt = now('+20 days')->setTime(10, 20);

        $articleId =
            static::getFactory()->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                ->setPublishingStatus(PublishingStatus::PUBLISHED)
                ->setPublishedAt($this->publishedAt)
                ->addAuthor( static::getUser(User::ID_TESTER) )
                ->save()->getId();

        $this->article = static::getFactory()->createArticle()->load($articleId);
        $this->assertTrue($this->article->isUpcoming());
    }


    public function testTheArticleIsLiveAndIndexableWithNoDateStillAhead() : void
    {
        $html = $this->fetchHtml($this->article->getUrl(), Request::METHOD_GET, false);

        $this->assertStringContainsString('<meta name="robots" content="index,follow,max-image-preview:large">', $html);

        // nowhere on the page, in either format: not the meta strip's, nor the meta tags' or the JSON-LD's
        $this->assertStringNotContainsString($this->publishedAt->format('d/m/Y'), $html);
        $this->assertStringNotContainsString($this->publishedAt->format('Y-m-d'), $html);

        $this->assertMatchesRegularExpression('#<i class="fa-solid fa-book"></i> Pubblicato\s*</span>#', $html);
    }


    public function testTheStructuredDataLeaveTheDateOut() : void
    {
        $html = $this->fetchHtml($this->article->getUrl(), Request::METHOD_GET, false);

        $this->assertStringNotContainsString('<meta property="article:published_time"', $html);
        $this->assertMatchesRegularExpression('#<meta property="article:modified_time" content="([^"]+)">#', $html);
        preg_match('#<meta property="article:modified_time" content="([^"]+)">#', $html, $arrMatches);
        $this->assertLessThanOrEqual(now(), new DateTimeImmutable($arrMatches[1]));

        $this->assertMatchesRegularExpression('#<script type="application/ld\+json">(.*?)</script>#s', $html);
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $arrMatches);
        $arrData = json_decode($arrMatches[1], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('Article', $arrData['@type']);
        $this->assertSame($this->article->getTitle(), $arrData['headline']);
        $this->assertArrayNotHasKey('datePublished', $arrData);
        $this->assertLessThanOrEqual(now(), new DateTimeImmutable($arrData['dateModified']));
    }


    public function testTheListsShowNoDateStillAhead() : void
    {
        // its author's page lists it first, with the date of its last edit
        $html = $this->fetchHtml( static::getUser(User::ID_TESTER)->getUrl(), Request::METHOD_GET, false );
        $this->assertStringContainsString($this->article->getTitle(), $html);
        $this->assertStringNotContainsString($this->publishedAt->format('d/m/Y'), $html);
    }


    public function testTheCalendarShowsItToEveryone() : void
    {
        // a visitor here, but the events know no user: the same for whoever is logged in
        $event = $this->findInTheCalendar($this->article);
        $this->assertNotNull($event, "The calendar leaves out a published article until its date");
        $this->assertSame($this->article->getTitle(), $event['title']);
        $this->assertSame($this->publishedAt->format('Y-m-d H:i'), $event['start']);

        // the page shows the days before its data-max-date only
        $calendar = static::$client->request(Request::METHOD_GET, '/calendario')->filter('#calendar');
        $this->assertGreaterThan($this->publishedAt->format('Y-m-d'), $calendar->attr('data-max-date'));

        // what is already out is there too
        $this->assertNotNull( $this->findInTheCalendar( static::getArticle() ) );
    }


    public function testTheCalendarShowsOnlyWhatIsPublished() : void
    {
        static::getFactory()->createArticleEditor()
            ->load( $this->article->getId() )
            ->setPublishingStatus(PublishingStatus::READY_FOR_REVIEW)
            ->save();

        $this->assertNull($this->findInTheCalendar($this->article), "The calendar shows an article not published yet");
    }


    public static function whoCanEditProvider() : array
    {
        return [
            // its author and the staff edit it: they see when it goes out, on the page
            'author'    => ['author', true],
            'editor'    => ['editor', true],
            // a registered user who can't edit it gets what a visitor gets
            'reader'    => ['reader', false]
        ];
    }


    #[DataProvider('whoCanEditProvider')]
    public function testADateStillAheadShowsOnlyToWhoCanEditTheArticle(string $who, bool $seesTheDate) : void
    {
        $this->loginWithForgedPhpBBCookies( $this->findUser($who) );

        $crawler = static::$client->request(Request::METHOD_GET, $this->article->getUrl());
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());

        $strip = $crawler->filter('#tli-article-meta-strip')->text();

        if($seesTheDate) {

            $this->assertStringContainsString('Pubblicato: ' . $this->publishedAt->format('d/m/Y, H:i'), $strip);

        } else {

            $this->assertStringContainsString('Pubblicato', $strip);
            $this->assertStringNotContainsString('Pubblicato:', $strip);
            $this->assertStringNotContainsString($this->publishedAt->format('d/m/Y'), $strip);
        }
    }


    // the article's event, among the ones around its date, as the calendar's page asks for them
    private function findInTheCalendar(Article $article) : ?array
    {
        static::$client->request(Request::METHOD_GET, '/calendario/eventi', [
            'start' => $article->getPublishedAt()->modify('-1 day')->format('Y-m-d'),
            'end'   => $article->getPublishedAt()->modify('+1 day')->format('Y-m-d')
        ]);
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());

        $arrEvents = json_decode((string)static::$client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $path      = parse_url($article->getUrl(), PHP_URL_PATH);

        return array_find($arrEvents, fn(array $event) => parse_url($event['url'], PHP_URL_PATH) === $path);
    }


    // the tester, author of the article; a member of the staff; a plain registered user other than the tester
    private function findUser(string $who) : int
    {
        if( $who === 'author' ) {
            return User::ID_TESTER;
        }

        $memberOf = fn(string $groupNames) => "
            SELECT 1 FROM " . $this->forumTable('user_group') . " AS user_group
            INNER JOIN " . $this->forumTable('groups') . " AS `groups` ON `groups`.group_id = user_group.group_id
            WHERE user_group.user_id = users.user_id AND user_group.user_pending = 0 AND `groups`.group_name IN($groupNames)
        ";

        // user_type 0: a normal user, no founder (3), whom the login takes
        $userId =
            $this->getConnection()->fetchOne("
                SELECT users.user_id FROM " . $this->forumTable('users') . " AS users
                WHERE
                    users.user_type = 0 AND users.user_id <> ? AND
                    " . ($who === 'editor' ? "" : "NOT ") . "EXISTS(" . $memberOf("'TLI-Staff', 'GLOBAL_MODERATORS'") . ") AND
                    NOT EXISTS(" . $memberOf("'ADMINISTRATORS'") . ")
                ORDER BY users.user_id LIMIT 1
            ", [User::ID_TESTER]);

        if( $userId === false ) {
            $this->markTestSkipped("The forum has no user to log in as the $who");
        }

        return (int)$userId;
    }


    private function loginWithForgedPhpBBCookies(int $userId) : void
    {
        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');

        $conn = $this->getConnection();

        $conn->executeStatement(
            "REPLACE INTO " . $this->forumTable('sessions') . "
                (session_id, session_user_id, session_last_visit, session_start, session_time,
                 session_ip, session_browser, session_forwarded_for, session_page, session_autologin)
            VALUES (?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), '127.0.0.1', 'phpunit', '', 'index.php', 1)",
            [$this->fakeSessionId($userId), $userId]
        );

        $conn->executeStatement(
            "REPLACE INTO " . $this->forumTable('sessions_keys') . " (key_id, user_id, last_ip, last_login)
            VALUES (MD5(?), ?, '127.0.0.1', UNIX_TIMESTAMP())",
            [self::FAKE_PHPBB_RAW_KEY_PREFIX . $userId, $userId]
        );

        $this->arrForgedUserIds[] = $userId;

        $cookieBasename = phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB;
        $cookieJar      = static::$client->getCookieJar();
        $cookieJar->set( new Cookie($cookieBasename . 'u',   (string)$userId) );
        $cookieJar->set( new Cookie($cookieBasename . 'sid', $this->fakeSessionId($userId)) );
        $cookieJar->set( new Cookie($cookieBasename . 'k',   self::FAKE_PHPBB_RAW_KEY_PREFIX . $userId) );
    }


    // any 32-char id works: the Symfony-side lookup only joins sessions + sessions_keys by exact value
    private function fakeSessionId(int $userId) : string { return md5(self::class . $userId); }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }


    private function forumTable(string $tableName) : string
    {
        return $_ENV["APP_FORUM_DB_NAME"] . ".phpbb_" . $tableName;
    }


    #[\Override]
    protected function tearDown() : void
    {
        $conn = $this->getConnection();

        // with its junctions and search document; a run stopped half-way is swept by title
        static::deleteTestArticles(self::FIXTURE_TITLE_PREFIX, isset($this->article) ? [$this->article->getId()] : []);

        foreach($this->arrForgedUserIds as $userId) {

            $conn->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions') . " WHERE session_id = ? AND session_user_id = ?",
                [$this->fakeSessionId($userId), $userId]
            );

            $conn->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions_keys') . " WHERE key_id = MD5(?) AND user_id = ?",
                [self::FAKE_PHPBB_RAW_KEY_PREFIX . $userId, $userId]
            );
        }

        parent::tearDown();
    }
}
