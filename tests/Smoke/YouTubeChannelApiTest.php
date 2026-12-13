<?php
namespace App\Tests\Smoke;

use App\Service\YouTubeChannelApi;
use App\Tests\BaseT;
use DateTimeImmutable;
use ReflectionMethod;
use stdClass;
use Symfony\Bridge\PhpUnit\Attribute\UseRecord;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * YouTubeChannelApi's request and parser against a real answer of YouTube's, recorded by Symfony's HTTP recorder
 * (#[UseRecord], 8.2: in the test env it sits under the container's http_client) and replayed at every run: no network,
 * no quota, and a request that no longer matches the recorded one fails ("No recorded response for GET …").
 *
 * The recording belongs to the box that made it and is never committed (*.har in .gitignore, Zane's choice): it is
 * YouTubeChannelApiTest/<method>.har, next to this file. Where it is missing, or to take a newer answer, record it
 * live (it needs APP_YOUTUBE_API_KEY, which the file has masked, and costs 1 unit of quota a method):
 *
 *   SYMFONY_HTTP_RECORDER=record php bin/phpunit tests/Smoke/YouTubeChannelApiTest.php
 *
 * or one method only, with --filter <method>
 *
 * The homepage and the newsletter tests still reach YouTube live when its answer stored in var/ is older than 48 hours
 */
class YouTubeChannelApiTest extends BaseT
{
    // not the name getLatestVideos() stores under, which the homepage would then take for a fresh answer
    const string STORED_RESPONSE_NAME = 'youtube_latest-videos_YouTubeChannelApiTest';
    // "SVUOTARE CESTINO NASCOSTO DI #whatsapp" (2025-05-03) and the end of Windows 10's support (2025-10-06)
    const string SHORT_VIDEO_ID = 'ktCwVMtpnPg';
    const string LONG_VIDEO_ID  = 'Ts0Zym4xs6A';

    protected ?string $storedResponseFile = null;


    #[\Override]
    protected function tearDown() : void
    {
        if( $this->storedResponseFile !== null && is_file($this->storedResponseFile) ) {
            unlink($this->storedResponseFile);
        }

        parent::tearDown();
    }


    #[UseRecord]
    public function testLatestVideosFromTheRecordedAnswer() : void
    {
        $youTube = static::getService(YouTubeChannelApi::class);
        $this->assertInstanceOf(YouTubeChannelApi::class, $youTube);

        $projectDir = static::getService(ProjectDir::class);
        $this->assertInstanceOf(ProjectDir::class, $projectDir);
        $this->storedResponseFile = $projectDir->getVarDirFromFilePath(static::STORED_RESPONSE_NAME . '.json');

        // the request getLatestVideos() makes when its cache is empty: the one recorded
        $arrVideos =
            new ReflectionMethod($youTube, 'getLatestVideosUncached')
                ->invoke($youTube, 10, static::STORED_RESPONSE_NAME);

        $this->assertIsArray($arrVideos);
        $this->assertNotEmpty($arrVideos, "No video in the recorded answer");
        $this->assertLessThanOrEqual(10, count($arrVideos));

        foreach($arrVideos as $video) {

            $this->assertInstanceOf(stdClass::class, $video);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{11}$/', $video->id);
            $this->assertSame('youtube', $video->source);
            $this->assertSame("https://www.youtube.com/watch?v={$video->id}", $video->url);
            $this->assertStringStartsWith("https://www.youtube-nocookie.com/embed/{$video->id}?", $video->embedUrl);
            $this->assertNotSame('', trim($video->title));

            // the homepage's player shows medium; the newsletter and LinkedIn the large one, maxres or high
            foreach(['medium', 'high'] as $size) {
                $this->assertStringStartsWith('https://', $video->thumbnails->$size->url ?? '', "No $size thumbnail");
            }

            $this->assertSame( ($video->thumbnails->maxres ?? $video->thumbnails->high)->url, $video->largeThumbnailUrl );

            // the newsletter's text under the thumbnail: the description up to its first blank line
            $this->assertTrue( str_starts_with($video->abstract, $video->firstParagraph) );
            $this->assertDoesNotMatchRegularExpression('/\R\s*\R/u', $video->firstParagraph);

            // when the video came out, on our time zone
            $this->assertInstanceOf(DateTimeImmutable::class, $video->publishedAt);
            $this->assertSame(date_default_timezone_get(), $video->publishedAt->getTimezone()->getName());
        }

        $arrDates = array_map(fn(stdClass $video) => $video->publishedAt, $arrVideos);
        $arrNewestFirst = $arrDates;
        usort($arrNewestFirst, fn(DateTimeImmutable $date1, DateTimeImmutable $date2) => $date2 <=> $date1);
        $this->assertSame($arrNewestFirst, $arrDates, "The videos aren't newest first");

        // the answer is also stored as it came, for when YouTube fails: read back, it gives the same videos
        $arrStoredVideos =
            new ReflectionMethod($youTube, 'getStoredResponse')->invoke($youTube, static::STORED_RESPONSE_NAME);

        $this->assertEquals($arrVideos, $arrStoredVideos);
    }


    /**
     * Two of the channel's videos: a Short (15 seconds, vertical) and a long one (9 minutes, 16:9). videos.list gives
     * no "Short" flag: getShortIds() reads the length and the aspect ratio
     */
    #[UseRecord]
    public function testShortsFromTheRecordedAnswer() : void
    {
        $youTube = static::getService(YouTubeChannelApi::class);
        $this->assertInstanceOf(YouTubeChannelApi::class, $youTube);

        // the request getShortIds() makes when its cache is empty: the one recorded
        $arrShortIds =
            new ReflectionMethod($youTube, 'getShortIdsUncached')
                ->invoke($youTube, [static::SHORT_VIDEO_ID, static::LONG_VIDEO_ID]);

        $this->assertSame([static::SHORT_VIDEO_ID], $arrShortIds);
    }
}
