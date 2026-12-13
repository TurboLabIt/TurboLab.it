<?php
namespace App\Tests\Smoke;

use App\Exception\YouTubeException;
use App\Service\Newsletter;
use App\Service\YouTubeChannelApi;
use App\Tests\BaseT;
use DateTimeImmutable;
use DateTimeZone;
use ReflectionClass;
use ReflectionMethod;
use stdClass;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

use function Symfony\Component\Clock\now;


/**
 * The newsletter's video section: the videos out in the last week (as its articles and topics), newest first, each with
 * its title, its 1280x720 thumbnail (the player, in the web copy), the first paragraph of its description and a "Guarda
 * il video" button; then the Shorts, as a list; a week without videos says so; the channel's link, always. YouTube is a
 * stub of each test's own kernel, whose list went through the real parser: nothing reaches YouTube
 */
class NewsletterVideosTest extends BaseT
{
    // 11 characters, as YouTube's IDs
    const string LONG_NEWEST    = 'tliTestLon1';
    const string SHORT          = 'tliTestShrt';
    const string LONG_OLDER     = 'tliTestLon2';
    const string OUT_OF_THE_WEEK= 'tliTestOld0';

    const string NO_NEW_VIDEOS  = 'Questa settimana non sono stati pubblicati nuovi video';

    protected array $shortIdsAskedFor = [];


    public function testTheWeeksVideosComeFirstAndTheShortsLast() : void
    {
        $this->bootWithYouTube([self::SHORT]);
        $html = $this->fetchPreview();

        // newest first, the Short after the older video though it came out later, the video out of the week nowhere
        $this->assertSame([self::LONG_NEWEST, self::LONG_OLDER, self::SHORT], $this->videoIdsInOrder($html));
        $this->assertStringNotContainsString(self::OUT_OF_THE_WEEK, $html);
        $this->assertSame([self::LONG_NEWEST, self::SHORT, self::LONG_OLDER], $this->shortIdsAskedFor,
            "Only the week's videos are worth a call to YouTube");

        $crawler = new Crawler($html);

        $thumbnails = $crawler->filter('img[src^="https://i.ytimg.com/"]');
        $this->assertSame([
            // maxres; high where a video has none
            'https://i.ytimg.com/vi/' . self::LONG_NEWEST . '/maxresdefault.jpg',
            'https://i.ytimg.com/vi/' . self::LONG_OLDER . '/hqdefault.jpg'
        ], $thumbnails->each(fn(Crawler $img) => $img->attr('src')));

        // Outlook ignores max-width: without it, 1280 pixels
        $this->assertSame(['548', '548'], $thumbnails->each(fn(Crawler $img) => $img->attr('width')));

        $this->assertSame([
            $this->watchUrl(self::LONG_NEWEST), $this->watchUrl(self::LONG_OLDER)
        ], $this->buttonsTo($crawler, 'Guarda il video'));

        // up to the first blank line; a line break alone doesn't end it
        $text = preg_replace('/\s+/u', ' ', $crawler->filter('body')->text());
        $this->assertStringContainsString('Il primo paragrafo.', $text);
        $this->assertStringNotContainsString('Il secondo paragrafo', $text);
        $this->assertStringContainsString('Una riga sola, senza paragrafi vuoti.', $text);

        $this->assertStringContainsString('Shorts:', $text);
        $this->assertStringNotContainsString(self::NO_NEW_VIDEOS, $text);
        $this->assertChannelLinkComesLast($html, self::SHORT);

        $this->assertCount(5, $crawler->filter('body h2'));
    }


    public function testTheWebCopyHasThePlayers() : void
    {
        $this->bootWithYouTube([self::SHORT]);
        $body = $this->buildWebCopy();

        // each player is stored as its placeholder, which the page turns back into the player
        preg_match_all('/==###youtube::code::([\w-]+)###==/', $body, $arrMatches);
        $this->assertSame([self::LONG_NEWEST, self::LONG_OLDER], $arrMatches[1]);

        $this->assertSame(2, substr_count($body, '» Guarda il video:'));
        $this->assertStringContainsString('Il primo paragrafo.', $body);
        $this->assertStringNotContainsString('Il secondo paragrafo', $body);
        $this->assertStringNotContainsString(self::OUT_OF_THE_WEEK, $body);

        // the Short, a link after the players
        $this->assertGreaterThan(
            strpos($body, '==###youtube::code::' . self::LONG_OLDER),
            strpos($body, $this->watchUrl(self::SHORT))
        );

        $this->assertStringNotContainsString(self::NO_NEW_VIDEOS, $body);
        $this->assertChannelLinkComesLast($body, self::SHORT);
    }


    public function testAWeekWithoutVideosSaysSo() : void
    {
        $this->bootWithYouTube([], [self::OUT_OF_THE_WEEK]);

        $html = $this->fetchPreview();
        $crawler = new Crawler($html);

        $this->assertStringContainsString(self::NO_NEW_VIDEOS, $crawler->filter('body')->text());
        $this->assertCount(0, $crawler->filter('img[src^="https://i.ytimg.com/"]'));
        $this->assertSame([], $this->buttonsTo($crawler, 'Guarda il video'));
        $this->assertSame([], $this->videoIdsInOrder($html));
        $this->assertSame([], $this->shortIdsAskedFor, "No video, no call to YouTube");
        $this->assertCount(1, $crawler->filter('a[href="' . YouTubeChannelApi::CHANNEL_URL . '"]'));

        $body = $this->buildWebCopy();
        $this->assertStringContainsString(self::NO_NEW_VIDEOS, $body);
        $this->assertStringNotContainsString('youtube::code', $body);
        $this->assertStringContainsString(YouTubeChannelApi::CHANNEL_URL, $body);
    }


    public function testAWeekWithOnlyShortsListsThem() : void
    {
        $this->bootWithYouTube([self::SHORT], [self::SHORT, self::OUT_OF_THE_WEEK]);

        $html = $this->fetchPreview();
        $crawler = new Crawler($html);
        $text = $crawler->filter('body')->text();

        $this->assertStringContainsString('Shorts:', $text);
        $this->assertStringNotContainsString(self::NO_NEW_VIDEOS, $text, "A week with a Short has a new video");
        $this->assertSame([self::SHORT], $this->videoIdsInOrder($html));
        $this->assertCount(0, $crawler->filter('img[src^="https://i.ytimg.com/"]'));
        $this->assertSame([], $this->buttonsTo($crawler, 'Guarda il video'));
        $this->assertChannelLinkComesLast($html, self::SHORT);

        $body = $this->buildWebCopy();
        $this->assertStringNotContainsString(self::NO_NEW_VIDEOS, $body);
        $this->assertStringNotContainsString('youtube::code', $body);
        $this->assertChannelLinkComesLast($body, self::SHORT);
    }


    public function testWhenTheShortsCannotBeToldApartTheyGoWithTheOthers() : void
    {
        $this->bootWithYouTube(null);
        $crawler = new Crawler( $this->fetchPreview() );

        $this->assertSame([
            $this->watchUrl(self::LONG_NEWEST), $this->watchUrl(self::SHORT), $this->watchUrl(self::LONG_OLDER)
        ], $this->buttonsTo($crawler, 'Guarda il video'));

        $this->assertStringNotContainsString('Shorts:', $crawler->filter('body')->text());
    }


    /**
     * A kernel of the test's own, whose YouTube has $arrVideoIds (all of them by default), and tells these Shorts apart
     * (null: it fails to)
     */
    protected function bootWithYouTube(?array $arrShortIds, ?array $arrVideoIds = null) : void
    {
        $arrVideos = $this->parseVideos($arrVideoIds);

        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');

        $youTube = $this->createStub(YouTubeChannelApi::class);
        $youTube->method('getLatestVideos')->willReturn($arrVideos);
        $youTube
            ->method('getShortIds')
            ->willReturnCallback(function(array $arrVideoIds) use($arrShortIds) : array {

                $this->shortIdsAskedFor = $arrVideoIds;

                if( $arrShortIds === null ) {
                    throw new YouTubeException(Response::HTTP_FORBIDDEN, '{"error": {"code": 403, "message": "quotaExceeded"}}');
                }

                return array_values( array_intersect($arrVideoIds, $arrShortIds) );
            });

        // before anything builds the real one: the newsletter gets this
        static::getContainer()->set(YouTubeChannelApi::class, $youTube);
    }


    /** A playlistItems answer, through the real parser: the videos as getLatestVideos() gives them, newest first */
    protected function parseVideos(?array $arrVideoIds) : array
    {
        $arrFixtures = [
            self::LONG_NEWEST       => ['-1 day',  "Il primo paragrafo.\r\n \r\nIl secondo paragrafo, che non si vede.", true],
            self::SHORT             => ['-2 days', '', true],
            self::LONG_OLDER        => ['-3 days', "Una riga\nsola, senza paragrafi vuoti.", false],
            self::OUT_OF_THE_WEEK   => ['-8 days', 'Uscito la settimana scorsa.', true],
        ];

        $arrItems = [];
        foreach($arrFixtures as $videoId => [$publishedAgo, $description, $hasMaxRes]) {

            if( $arrVideoIds !== null && !in_array($videoId, $arrVideoIds, true) ) {
                continue;
            }

            $publishedAt =
                now($publishedAgo)->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');

            $arrThumbnails = [
                'medium'    => ['url' => "https://i.ytimg.com/vi/$videoId/mqdefault.jpg", 'width' => 320, 'height' => 180],
                'high'      => ['url' => "https://i.ytimg.com/vi/$videoId/hqdefault.jpg", 'width' => 480, 'height' => 360]
            ];

            if($hasMaxRes) {
                $arrThumbnails['maxres'] = ['url' => "https://i.ytimg.com/vi/$videoId/maxresdefault.jpg", 'width' => 1280, 'height' => 720];
            }

            $arrItems[] = [
                'kind'      => 'youtube#playlistItem',
                'snippet'   => [
                    'publishedAt'   => $publishedAt,
                    'title'         => "Video di prova $videoId",
                    'description'   => $description,
                    'thumbnails'    => $arrThumbnails,
                    'resourceId'    => ['kind' => 'youtube#video', 'videoId' => $videoId]
                ],
                'contentDetails'    => ['videoId' => $videoId, 'videoPublishedAt' => $publishedAt],
                'status'            => ['privacyStatus' => 'public']
            ];
        }

        // the parser needs none of the service's dependencies
        $parser = new ReflectionClass(YouTubeChannelApi::class)->newInstanceWithoutConstructor();

        $arrVideos =
            new ReflectionMethod($parser, 'parseLatestVideosResponse')
                ->invoke($parser, json_encode(['kind' => YouTubeChannelApi::RESPONSE_KIND, 'items' => $arrItems]));

        $this->assertIsArray($arrVideos);
        $this->assertContainsOnlyInstancesOf(stdClass::class, $arrVideos);
        $this->assertInstanceOf(DateTimeImmutable::class, array_first($arrVideos)?->publishedAt);
        return $arrVideos;
    }


    /** The e-mail, as the preview shows it */
    protected function fetchPreview() : string
    {
        $this->browse( $this->generateUrl('app_newsletter_preview') );
        $this->assertResponseIsSuccessful();

        return (string)static::$client->getResponse()->getContent();
    }


    /** The web copy, built and not saved */
    protected function buildWebCopy() : string
    {
        $newsletter = static::getService(Newsletter::class);
        $this->assertInstanceOf(Newsletter::class, $newsletter);

        return (string)$newsletter->loadContent()->loadRecipients()->saveOnTheWeb(false)?->getBody();
    }


    protected function watchUrl(string $videoId) : string { return "https://www.youtube.com/watch?v=$videoId"; }


    /** The test videos the HTML links, in the order of their first link */
    protected function videoIdsInOrder(string $html) : array
    {
        preg_match_all('/watch\?v=(tliTest\w+)/', $html, $arrMatches);
        return array_values( array_unique($arrMatches[1]) );
    }


    /** Where the buttons with this text lead (Inky makes a button a link in a table.button) */
    protected function buttonsTo(Crawler $crawler, string $text) : array
    {
        return
            $crawler
                ->filter('table.button a')
                ->reduce(fn(Crawler $link) => trim($link->text()) === $text)
                ->each(fn(Crawler $link) => $link->attr('href'));
    }


    protected function assertChannelLinkComesLast(string $html, string $lastVideoId) : void
    {
        $channelLinkAt = strpos($html, YouTubeChannelApi::CHANNEL_URL);
        $this->assertNotFalse($channelLinkAt, "No link to the channel");
        $this->assertGreaterThan(strrpos($html, $this->watchUrl($lastVideoId)), $channelLinkAt);
    }
}
