<?php
namespace App\Tests\Smoke;

use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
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
 * latest articles leave it out, and the years the planner's and Christmas's tests set their clocks in are far from it
 */
class UpcomingArticleTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-upcoming-article-';

    private DateTimeImmutable $publishedAt;
    private Article $article;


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
        $this->loginBrowserAs( $this->findUser($who) );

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
        return match($who) {
            'author'    => User::ID_TESTER,
            'editor'    => $this->findEditorId(),
            default     => $this->findRegisteredUserId()
        };
    }


    #[\Override]
    protected function tearDown() : void
    {
        // with its junctions and search document; a run stopped half-way is swept by title
        static::deleteTestArticles(self::FIXTURE_TITLE_PREFIX, isset($this->article) ? [$this->article->getId()] : []);
        parent::tearDown();
    }
}
