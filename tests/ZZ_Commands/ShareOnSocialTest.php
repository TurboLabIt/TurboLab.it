<?php
namespace App\Tests\ZZ_Commands;

use App\Command\ShareOnSocialCommand;
use App\Service\YouTubeChannelApi;
use App\Tests\BaseT;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use TurboLabIt\BaseCommand\Service\ProjectDir;
use TurboLabIt\MessengersBundle\FacebookPageMessenger;
use TurboLabIt\MessengersBundle\LinkedInPageMessenger;
use TurboLabIt\MessengersBundle\TelegramMessenger;
use TurboLabIt\MessengersBundle\TwitterMessenger;

use function Symfony\Component\Clock\now;


/**
 * Every run of ShareOnSocial is in this class: the command locks itself server-wide while it runs, and ParaTest runs the
 * test classes side by side, so a second class running it would find the lock taken.
 *
 * A run reads the YouTube list the cache holds (YouTubeChannelApi::getLatestVideos(), the same entry as the homepage):
 * 17 minutes old at most by day, up to 3 hours when fetched before 06:00, 170 minutes when the API fails. The runs
 * shared the videos published in the 15 minutes before them, so a video the cached list didn't have yet was outside
 * the window of the run whose fresh list had it, and was never shared (found reading the code, 2026-11-29). Each
 * scenario below lost the video that way.
 *
 * Nothing here reaches a network: the YouTube API answers from a MockHttpClient with the channel as it is at the
 * clock's time, through the real cache code on an array cache that follows the clock, and the four messengers are
 * stubs that write down what they were given. Unless a test says otherwise, the runs are built as in production (no
 * random items when nothing is new), on a clock set in 2041, where dev0's data has no article
 */
class ShareOnSocialTest extends BaseT
{
    use ClockSensitiveTrait;

    private const string NEW_VIDEO_ID   = 'tliNewVideo';
    private const string NEW_VIDEO_URL  = 'https://www.youtube.com/watch?v=' . self::NEW_VIDEO_ID;

    private string $workDir;
    private string $stateFilePath;
    private YouTubeChannelApi $youTube;
    // video ID => publication time: the channel as the API would list it
    private array $channel = [];
    private bool $apiIsDown = false;
    private int $apiCalls = 0;
    private array $posted = [];
    // what LinkedIn, the last service, throws instead of posting
    private ?\Throwable $linkedInFailure = null;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        $this->workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('tli-share-on-social-test-');
        new Filesystem()->mkdir($this->workDir . DIRECTORY_SEPARATOR . 'var');
        $this->stateFilePath = $this->workDir . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'share-on-social.json';

        $this->channel = ['tliOldVideo' => new DateTimeImmutable('2041-06-01 15:00:00')];
        $this->youTube = $this->buildYouTubeChannelApi();
    }


    /** [what happens and when; when the new video must be shared (once)] */
    public static function cacheScenarioProvider() : iterable
    {
        // CACHE_MINUTES (17) outlives the 15 minutes between runs: the list a run fetched is still the one the next reads
        yield 'the previous run filled the cache' => [[
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:15', 'run'],
            ['2041-06-12 12:30', 'run'],
            ['2041-06-12 12:45', 'run'],
            ['2041-06-12 13:00', 'run'],
        ], '2041-06-12 12:30'];

        // any cache life would do: a visit refills the list at any time, just before a run
        yield 'the homepage filled the cache before the run' => [[
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:20', 'homepage'],
            ['2041-06-12 12:25', 'publish'],
            ['2041-06-12 12:30', 'run'],
            ['2041-06-12 12:45', 'run'],
            ['2041-06-12 13:00', 'run'],
        ], '2041-06-12 12:45'];

        // fetched before 06:00, the list lasts 3 hours: the first run of the day looks back to midnight, on a list from 05:58
        yield 'the night list is still there after the quiet hours' => [[
            ['2041-06-12 05:58', 'homepage'],
            ['2041-06-12 07:10', 'publish'],
            ['2041-06-12 08:00', 'run'],
            ['2041-06-12 08:15', 'run'],
            ['2041-06-12 08:30', 'run'],
            ['2041-06-12 08:45', 'run'],
            ['2041-06-12 09:00', 'run'],
            ['2041-06-12 09:15', 'run'],
        ], '2041-06-12 09:00'];

        // the API fails: the last response stored on disk is served, and cached ten times as long (170 minutes)
        yield 'the API failed and the stored list was cached' => [[
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:20', 'api-down'],
            ['2041-06-12 12:20', 'homepage'],
            ['2041-06-12 12:40', 'publish'],
            ['2041-06-12 12:45', 'run'],
            ['2041-06-12 13:00', 'run'],
            ['2041-06-12 13:15', 'run'],
            ['2041-06-12 13:30', 'run'],
            ['2041-06-12 13:45', 'run'],
            ['2041-06-12 14:00', 'api-up'],
            ['2041-06-12 14:00', 'run'],
            ['2041-06-12 14:15', 'run'],
            ['2041-06-12 14:30', 'run'],
            ['2041-06-12 14:45', 'run'],
            ['2041-06-12 15:00', 'run'],
            ['2041-06-12 15:15', 'run'],
            ['2041-06-12 15:30', 'run'],
        ], '2041-06-12 15:15'];

        // the last run of the day is at 23:45, the first of the next day looks back to midnight only
        yield 'published after the last run of the day' => [[
            ['2041-06-12 23:45', 'run'],
            ['2041-06-12 23:50', 'publish'],
            ['2041-06-13 08:00', 'run'],
            ['2041-06-13 08:15', 'run'],
        ], '2041-06-13 08:00'];
    }


    #[DataProvider('cacheScenarioProvider')]
    public function testANewVideoIsSharedOnceWhateverTheCacheHeld(array $timeline, string $expectedSharedAt) : void
    {
        $this->play($timeline);

        $this->assertSame([$expectedSharedAt], $this->sharedAt(self::NEW_VIDEO_URL),
            "The new video must be shared once, by the first run whose list has it");
    }


    public function testTheVideoGoesToEveryService() : void
    {
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:15', 'run'],
            ['2041-06-12 12:30', 'run'],
        ]);

        $services = array_column( array_filter($this->posted, fn(array $post) => str_contains($post['text'], self::NEW_VIDEO_URL)), 'service');
        sort($services);
        $this->assertSame(['facebook', 'linkedin', 'telegram', 'twitter'], $services);
    }


    public function testARunReadsTheCachedListWithoutCallingTheApi() : void
    {
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'homepage'],
            ['2041-06-12 12:15', 'run'],
        ]);

        $this->assertSame(1, $this->apiCalls, "Each YouTube search is 100 of the 10,000 units a day: the runs must use the cache");
    }


    public function testTheFirstRunWithoutARecordTakesTheLastIntervalOnly() : void
    {
        // what the runs before this record existed have already shared
        $this->channel['tliSharedBefore'] = new DateTimeImmutable('2041-06-12 12:05:00');
        $this->play([
            ['2041-06-12 12:20', 'publish'],
            ['2041-06-12 12:30', 'run'],
        ]);

        $this->assertSame([], $this->sharedAt('https://www.youtube.com/watch?v=tliSharedBefore'));
        $this->assertSame(['2041-06-12 12:30'], $this->sharedAt(self::NEW_VIDEO_URL));
    }


    public function testADryRunRecordsNothing() : void
    {
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:30', 'dry-run'],
            ['2041-06-12 12:45', 'run'],
            ['2041-06-12 13:00', 'run'],
        ]);

        $this->assertSame(['2041-06-12 12:45'], $this->sharedAt(self::NEW_VIDEO_URL));
    }


    public function testARunLimitedToSomeServicesLeavesTheVideoToTheNextRun() : void
    {
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:30', 'telegram-only'],
            ['2041-06-12 12:45', 'run'],
            ['2041-06-12 13:00', 'run'],
        ]);

        $this->assertSame(['2041-06-12 12:30', '2041-06-12 12:45'], $this->sharedAt(self::NEW_VIDEO_URL));

        $facebookPosts = array_filter($this->posted, fn(array $post) => $post['service'] == 'facebook' && str_contains($post['text'], self::NEW_VIDEO_URL));
        $this->assertSame(['2041-06-12 12:45'], array_column($facebookPosts, 'at'));
    }


    public function testARunThatDiesWhileSharingDoesNotShareTheVideoAgain() : void
    {
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
        ]);

        // each service catches its own exceptions: an Error stops the whole run, after Telegram, Facebook and X
        $this->linkedInFailure = new \Error("Test: the run dies while sharing");
        static::mockTime( new DateTimeImmutable('2041-06-12 12:30') );

        try {
            $this->runShareOnSocial();
            $this->fail("The run should have died on LinkedIn");

        } catch(\Error $ex) {
            $this->assertSame("Test: the run dies while sharing", $ex->getMessage());
        }

        $this->linkedInFailure = null;
        $this->play([
            ['2041-06-12 12:45', 'run'],
            ['2041-06-12 13:00', 'run'],
        ]);

        $this->assertSame(['2041-06-12 12:30'], $this->sharedAt(self::NEW_VIDEO_URL),
            "A video is recorded before it's shared: once on Telegram, never twice");
    }


    public function testARunThatCannotRecordSharesNothing() : void
    {
        // a file where the record's folder should be
        $blocker = $this->workDir . DIRECTORY_SEPARATOR . 'blocker';
        touch($blocker);
        $this->stateFilePath = $blocker . DIRECTORY_SEPARATOR . 'share-on-social.json';

        $this->channel[self::NEW_VIDEO_ID] = new DateTimeImmutable('2041-06-12 12:25:00');
        static::mockTime( new DateTimeImmutable('2041-06-12 12:30') );

        $exception = null;
        try {
            $this->runShareOnSocial();

        } catch(IOExceptionInterface $ex) {
            $exception = $ex;
        }

        $this->assertNotNull($exception, "A run that can't record what it shares must stop");
        $this->assertSame([], $this->posted, "...before sharing anything: the next run would share it again");
    }


    public function testWhenYouTubeDoesNotAnswerTheArticlesGoOutAnyway() : void
    {
        // a published article in the window of the run: the quality test one, published at 23:59:59, so off production
        // (no quiet hours), where the article itself keeps the random items away
        $parameters     = $this->getTestParameters();
        $article        = static::getArticle();
        $publishedAt    = $article->getPublishedAt();
        $articlePath    = (string)parse_url($article->getUrl(), PHP_URL_PATH);

        // and no response stored yet: getLatestVideos() throws
        $this->apiIsDown = true;
        static::mockTime( $publishedAt->modify('+10 minutes') );
        $this->runShareOnSocial([], $parameters);

        $articlePosts = array_filter($this->posted, fn(array $post) => $post['service'] == 'telegram' && str_contains($post['text'], $articlePath));
        $this->assertCount(1, $articlePosts, "The article must go out even though YouTube didn't answer");

        // a video published meanwhile goes out with the next run that gets an answer
        $this->channel[self::NEW_VIDEO_ID] = $publishedAt->modify('+12 minutes');
        $this->apiIsDown = false;
        static::mockTime( $publishedAt->modify('+25 minutes') );
        $this->runShareOnSocial([], $parameters);

        $this->assertCount(1, $this->sharedAt(self::NEW_VIDEO_URL));
    }


    public function testTheCronOptionIsGone() : void
    {
        $command = $this->buildCommand( $this->getProdParameters() );
        $this->assertFalse($command->getDefinition()->hasOption('cron'));
    }


    public function testOnProductionNothingNewMeansNothingShared() : void
    {
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:15', 'run'],
        ]);

        $this->assertSame([], $this->posted, "A run in production shares no random article or video");
    }


    public function testOffProductionNothingNewSharesRandomItems() : void
    {
        static::mockTime( new DateTimeImmutable('2041-06-12 12:00') );
        $this->runShareOnSocial([], $this->getTestParameters());

        $telegramPosts = array_filter($this->posted, fn(array $post) => $post['service'] == 'telegram');
        $this->assertCount(3, $telegramPosts, "Off production, a run with nothing new shares 2 random articles and 1 random video");

        // the channel's only video, an old one: recorded, it would make the runs share again what came after it
        $this->assertSame(['2041-06-12 12:00'], $this->sharedAt('https://www.youtube.com/watch?v=tliOldVideo'));
        $arrState = json_decode((string)file_get_contents($this->stateFilePath), true);
        $this->assertSame('2041-06-12T11:45:00+02:00', $arrState[ShareOnSocialCommand::STATE_VIDEOS_SHARED_UNTIL],
            "The record of the first run (15 minutes back) mustn't go back to the random video");
    }


    public function testShareOnSocialCommand() : void
    {
        $command = static::getService(ShareOnSocialCommand::class);
        $result = $command->run( new ArrayInput([]), new ConsoleOutput() );
        $this->assertEquals(ShareOnSocialCommand::SUCCESS, $result);
    }


    private function play(array $timeline) : void
    {
        foreach($timeline as [$time, $event]) {

            static::mockTime( new DateTimeImmutable($time) );

            match($event) {
                'publish'       => $this->channel[self::NEW_VIDEO_ID] = new DateTimeImmutable($time),
                'homepage'      => $this->youTube->getLatestVideos(),
                'api-down'      => $this->apiIsDown = true,
                'api-up'        => $this->apiIsDown = false,
                'run'           => $this->runShareOnSocial(),
                'dry-run'       => $this->runShareOnSocial(['--dry-run' => true]),
                'telegram-only' => $this->runShareOnSocial(['--service' => ['telegram']]),
                default         => $this->fail('An event the timeline doesn\'t know'),
            };
        }
    }


    private function runShareOnSocial(array $arrInput = [], ?ParameterBagInterface $parameters = null) : string
    {
        $output = new BufferedOutput();
        $result = $this->buildCommand( $parameters ?? $this->getProdParameters() )->run(new ArrayInput($arrInput), $output);
        $txtOutput = $output->fetch();
        $this->assertSame(ShareOnSocialCommand::SUCCESS, $result, $txtOutput);

        return $txtOutput;
    }


    /** the times (Y-m-d H:i) at which the URL was posted on Telegram */
    private function sharedAt(string $url) : array
    {
        $posts = array_filter($this->posted, fn(array $post) => $post['service'] == 'telegram' && str_contains($post['text'], $url));
        return array_column($posts, 'at');
    }


    // all the command reads of its parameters is the environment
    private function getProdParameters() : ParameterBag { return new ParameterBag(['kernel.environment' => 'prod']); }

    private function getTestParameters() : ParameterBag { return new ParameterBag(['kernel.environment' => 'test']); }


    private function buildCommand(ParameterBagInterface $parameters) : ShareOnSocialCommand
    {
        $fxPost = function(string $service, string $text) : void {
            $this->posted[] = ['service' => $service, 'at' => now()->format('Y-m-d H:i'), 'text' => $text];
        };

        $telegram = $this->createStub(TelegramMessenger::class);
        $telegram->method('setMessageButtons')->willReturnSelf();
        $telegram->method('sendMessageToChannel')->willReturnCallback(function(string $message) use($fxPost) {
            $fxPost('telegram', $message);
            return (object)['ok' => true, 'result' => (object)['message_id' => count($this->posted)]];
        });
        $telegram->method('sendErrorMessage')->willReturnCallback(function(string $message) use($fxPost) {
            $fxPost('telegram-errors', $message);
            return (object)['ok' => true];
        });
        $telegram->method('buildNewMessageUrl')->willReturn('https://t.me/test/1');

        $facebook = $this->createStub(FacebookPageMessenger::class);
        $facebook->method('sendUrl')->willReturnCallback(function(string $url) use($fxPost) {
            $fxPost('facebook', $url);
            return 'test-post';
        });
        $facebook->method('buildMessageUrl')->willReturn('https://www.facebook.com/test-post');

        $twitter = $this->createStub(TwitterMessenger::class);
        $twitter->method('sendMessage')->willReturnCallback(function(?string $message) use($fxPost) {
            $fxPost('twitter', (string)$message);
            return 'test-post';
        });
        $twitter->method('buildMessageUrl')->willReturn('https://x.com/test-post');

        $linkedIn = $this->createStub(LinkedInPageMessenger::class);
        $linkedIn->method('sendUrl')->willReturnCallback(function(string $title, string $url) use($fxPost) {

            if( !empty($this->linkedInFailure) ) {
                throw $this->linkedInFailure;
            }

            $fxPost('linkedin', $url);
            return 'urn:li:share:1';
        });
        $linkedIn->method('buildNewMessageUrl')->willReturn('https://www.linkedin.com/feed/update/urn:li:share:1');

        // every service the command talks to is a stub: a new one must be too
        return new ShareOnSocialCommand(
            static::getEntityManager(), $parameters, static::getFactory()->createArticleCollection(), $this->youTube,
            $telegram, $facebook, $twitter, $linkedIn, $this->stateFilePath
        );
    }


    /** the real service, on an array cache that follows the clock, with an API that answers with $this->channel */
    private function buildYouTubeChannelApi() : YouTubeChannelApi
    {
        $httpClient = new MockHttpClient(function(string $method, string $url) : MockResponse {

            $this->apiCalls++;

            if($this->apiIsDown) {
                return new MockResponse('{"error": {"code": 403, "message": "quotaExceeded"}}', ['http_code' => 403]);
            }

            parse_str((string)parse_url($url, PHP_URL_QUERY), $arrQuery);

            $arrPublished = array_filter($this->channel, fn(DateTimeImmutable $publishedAt) => $publishedAt <= now());
            arsort($arrPublished);

            $items = [];
            foreach( array_slice($arrPublished, 0, (int)$arrQuery['maxResults'], true) as $videoId => $publishedAt ) {

                $items[] = [
                    'id'        => ['kind' => 'youtube#video', 'videoId' => $videoId],
                    'snippet'   => [
                        'publishedAt'   => $publishedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                        'title'         => "Video $videoId",
                        'description'   => '',
                        'thumbnails'    => ['high' => ['url' => "https://i.ytimg.com/vi/$videoId/hqdefault.jpg"]]
                    ]
                ];
            }

            return new MockResponse(json_encode(['kind' => 'youtube#searchListResponse', 'items' => $items], JSON_THROW_ON_ERROR));
        });

        // the stored responses go to the work dir, never to the project's var/
        $projectDir = new ProjectDir( new ContainerBag( new Container( new ParameterBag(['kernel.project_dir' => $this->workDir]) ) ) );

        return new YouTubeChannelApi(
            ['apiKey' => 'no-key', 'channelId' => 'UCShareOnSocialTest'], $httpClient,
            new TagAwareAdapter( new ArrayAdapter(clock: new Clock()) ), $projectDir,
            // in production the list comes from the cache; elsewhere from a stored response, which would hide it
            new ParameterBag(['kernel.environment' => 'prod'])
        );
    }


    #[\Override]
    protected function tearDown() : void
    {
        new Filesystem()->remove($this->workDir);
        $this->channel = $this->posted = [];
        parent::tearDown();
    }
}
