<?php
namespace App\Tests\ZZ_Commands;

use App\Command\ShareOnSocialCommand;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\IndexNow;
use App\Service\Newsletter;
use App\Service\YouTubeChannelApi;
use App\Service\YouTubeOAuth;
use App\Tests\BaseT;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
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
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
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
 * The articles had a window of their own until 2026-11-29: the 15 minutes before the run, from midnight for the first
 * run of the day. An article out after the 23:45 run or during a run that failed was never shared, and on the two
 * mornings the clock changes the first run was an hour off. Each article case below fails on that window.
 *
 * Nothing here reaches a network: the YouTube API answers from a MockHttpClient with the channel as it is at the
 * clock's time, in the shape of the real playlistItems.list, through the real cache code on an array cache that follows
 * the clock, and the four messengers are stubs that write down what they were given. Unless a test says otherwise, the
 * runs are built as in production (no random items when nothing is new), on a clock set in 2041, where dev0's data has
 * no article. The articles of a test are rows in a transaction rolled back after it, seen by this connection only (the
 * planner's tests, in 2036, would find them scheduled)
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
    // video ID => its privacy, for the ones that aren't public; video ID => when it was added to the uploads playlist,
    // for one added before it came out
    private array $privacy = [];
    private array $addedToPlaylistAt = [];
    private bool $apiIsDown = false;
    private int $apiCalls = 0;
    private array $posted = [];
    // what LinkedIn, the last service, throws instead of posting: on every post, or on the article with this marker only
    private ?\Throwable $linkedInFailure = null;
    private ?string $linkedInFailsOn = null;
    // the marker in the title of each article published by the test (so in every post of it) => its ID
    private array $articleIds = [];
    // what IndexNow was sent (the time, the method, the endpoint, the JSON), and what it answers
    private array $indexNowRequests = [];
    private int $indexNowStatus = 200;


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


    public function testAVideoThatIsAReelOnFacebookIsNotSharedThereAsALink() : void
    {
        $reelId = ShareOnSocialCommand::VIDEOS_ON_FACEBOOK_AS_REELS[0];
        $this->channel[$reelId] = new DateTimeImmutable('2041-06-12 12:05:00');

        // a video like any other, out with it: it goes everywhere
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:06', 'publish'],
            ['2041-06-12 12:15', 'run'],
            ['2041-06-12 12:30', 'run'],
        ]);

        $arrServices = [];
        foreach(["https://www.youtube.com/watch?v=$reelId", self::NEW_VIDEO_URL] as $url) {

            $arrServices[$url] = array_column( array_filter($this->posted, fn(array $post) => str_contains($post['text'], $url)), 'service');
            sort($arrServices[$url]);
        }

        $this->assertSame([
            "https://www.youtube.com/watch?v=$reelId"   => ['linkedin', 'telegram', 'twitter'],
            self::NEW_VIDEO_URL                         => ['facebook', 'linkedin', 'telegram', 'twitter']
        ], $arrServices);
    }


    /** [the time of the run; whether the articles with an even ID go to Facebook as a photo] */
    public static function facebookPhotoDatesProvider() : array
    {
        return [
            'the day before the trial'  => ['2027-01-06 23:45', false],
            'its first run'             => ['2027-01-07 08:00', true],
            'its last run'              => ['2027-02-03 23:45', true],
            'the day after it'          => ['2027-02-04 08:00', false],
        ];
    }


    #[DataProvider('facebookPhotoDatesProvider')]
    public function testEveryOtherArticleIsAPhotoOnFacebookDuringTheTrial(string $runAt, bool $isTrial) : void
    {
        $runTime = new DateTimeImmutable($runAt);
        static::mockTime($runTime);

        // two articles in a row aren't always an even ID and an odd one: as many as it takes to have both
        $arrMarkers = [];
        while( count($arrMarkers) < 2 ) {

            $marker = $this->publishArticle( $runTime->modify('-5 minutes')->format('Y-m-d H:i:s') );
            $arrMarkers[ $this->articleIds[$marker] % 2 === 0 ? 'even' : 'odd' ] = $marker;
        }

        static::getEntityManager()->getConnection()->update(
            'article', ['abstract' => '<em>Muse</em> &egrave; l&#039;agente AI: R&amp;D'], ['id' => $this->articleIds[$arrMarkers['even']]]
        );

        $this->runShareOnSocial();

        $arrEven = $this->facebookPosts($arrMarkers['even']);
        $this->assertCount(1, $arrEven);
        $this->assertSame($isTrial ? 'facebook-photo' : 'facebook', $arrEven[0]['service']);

        if($isTrial) {

            $evenId = $this->articleIds[$arrMarkers['even']];
            $this->assertStringContainsString('/immagini/reg/', $arrEven[0]['image']);
            $this->assertStringStartsWith('https://turbolab.it/', $arrEven[0]['image'], "Facebook downloads it: never dev's address");
            $this->assertSame(
                "ShareOnSocialTest " . $arrMarkers['even'] . "\nhttps://turbolab.it/$evenId\n\nMuse è l'agente AI: R&D", $arrEven[0]['text']
            );
        }

        $arrOdd = $this->facebookPosts($arrMarkers['odd']);
        $this->assertCount(1, $arrOdd);
        $this->assertSame('facebook', $arrOdd[0]['service']);
    }


    public function testOnlyAPublicVideoIsShared() : void
    {
        // the channel's owner sees them in the uploads playlist; a search listed the public ones only
        $this->channel['tliPrivateVideo']   = new DateTimeImmutable('2041-06-12 12:05:00');
        $this->privacy['tliPrivateVideo']   = 'private';
        $this->channel['tliUnlistedVideo']  = new DateTimeImmutable('2041-06-12 12:06:00');
        $this->privacy['tliUnlistedVideo']  = 'unlisted';

        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:07', 'publish'],
            ['2041-06-12 12:15', 'run'],
            ['2041-06-12 12:30', 'run'],
        ]);

        $this->assertSame([], $this->sharedAt('https://www.youtube.com/watch?v=tliPrivateVideo'));
        $this->assertSame([], $this->sharedAt('https://www.youtube.com/watch?v=tliUnlistedVideo'));
        $this->assertSame(['2041-06-12 12:30'], $this->sharedAt(self::NEW_VIDEO_URL));
    }


    public function testAVideoIsSharedByWhenItCameOutNotByWhenItWasAddedToThePlaylist() : void
    {
        // uploaded at 11:00, out at 12:05: the record of the run at 12:00 is at 11:45
        $this->addedToPlaylistAt[self::NEW_VIDEO_ID] = new DateTimeImmutable('2041-06-12 11:00:00');

        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:15', 'run'],
            ['2041-06-12 12:30', 'run'],
        ]);

        $this->assertSame(['2041-06-12 12:30'], $this->sharedAt(self::NEW_VIDEO_URL));
    }


    public function testARunReadsTheCachedListWithoutCallingTheApi() : void
    {
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'homepage'],
            ['2041-06-12 12:15', 'run'],
        ]);

        $this->assertSame(1, $this->apiCalls, "A refresh is a call to the API: the runs read the list the homepage keeps in the cache");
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
        $article = $this->publishArticle('2041-06-12 12:05');

        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:30', 'dry-run'],
            ['2041-06-12 12:45', 'run'],
            ['2041-06-12 13:00', 'run'],
        ]);

        $this->assertSame(['2041-06-12 12:45'], $this->sharedAt(self::NEW_VIDEO_URL));
        $this->assertSame(['2041-06-12 12:45'], $this->sharedAt($article));
    }


    public function testARunLimitedToSomeServicesLeavesTheVideoToTheNextRun() : void
    {
        $article = $this->publishArticle('2041-06-12 12:05');

        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:30', 'telegram-only'],
            ['2041-06-12 12:45', 'run'],
            ['2041-06-12 13:00', 'run'],
        ]);

        foreach([self::NEW_VIDEO_URL, $article] as $item) {

            $this->assertSame(['2041-06-12 12:30', '2041-06-12 12:45'], $this->sharedAt($item));

            $facebookPosts = array_filter($this->posted, fn(array $post) => $post['service'] == 'facebook' && str_contains($post['text'], $item));
            $this->assertSame(['2041-06-12 12:45'], array_column($facebookPosts, 'at'));
        }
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


    public static function unwritableRecordProvider() : array
    {
        return [
            // a file where the record's folder should be: not even read
            'no folder for the record'          => [false],
            // the records of both, read, in a folder that can't take the new file (it's written aside and renamed)
            'a record that can\'t be replaced'  => [true],
        ];
    }


    #[DataProvider('unwritableRecordProvider')]
    public function testARunThatCannotRecordSharesNothing(bool $recordIsReadable) : void
    {
        if($recordIsReadable) {

            new Filesystem()->dumpFile($this->stateFilePath, json_encode([
                ShareOnSocialCommand::STATE_ARTICLES_SHARED_UNTIL   => ['publishedAt' => '2041-06-12T12:15:00+02:00', 'id' => 0],
                ShareOnSocialCommand::STATE_VIDEOS_SHARED_UNTIL     => '2041-06-12T12:15:00+02:00'
            ], JSON_THROW_ON_ERROR));

            chmod( dirname($this->stateFilePath), 0555 );

        } else {

            $blocker = $this->workDir . DIRECTORY_SEPARATOR . 'blocker';
            touch($blocker);
            $this->stateFilePath = $blocker . DIRECTORY_SEPARATOR . 'share-on-social.json';
        }

        $this->publishArticle('2041-06-12 12:25');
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
        $arrState = $this->readState();
        $this->assertSame('2041-06-12T11:45:00+02:00', $arrState[ShareOnSocialCommand::STATE_VIDEOS_SHARED_UNTIL],
            "The record of the first run (15 minutes back) mustn't go back to the random video");

        // the same for the random articles, old ones (a published article still to come could be one, on dev0)
        $this->assertSame(['publishedAt' => '2041-06-12T11:45:00+02:00', 'id' => 0], $arrState[ShareOnSocialCommand::STATE_ARTICLES_SHARED_UNTIL],
            "The record of the first run (15 minutes back) mustn't move to a random article");
    }


    /** [the articles, by key: their publication time; the runs; by key, when each must be shared: once, or never] */
    public static function articleScenarioProvider() : iterable
    {
        yield 'a regular run' => [
            ['article' => '2041-06-12 12:05'],
            ['2041-06-12 12:00', '2041-06-12 12:15', '2041-06-12 12:30'],
            ['article' => ['2041-06-12 12:15']]
        ];

        // the window was half-open, [12:00, 12:15): an article out on the quarter-hour went to the run after
        yield 'out at the time of the run' => [
            ['article' => '2041-06-12 12:15'],
            ['2041-06-12 12:00', '2041-06-12 12:15', '2041-06-12 12:30'],
            ['article' => ['2041-06-12 12:15']]
        ];

        yield 'scheduled after a run' => [
            ['article' => '2041-06-12 12:20'],
            ['2041-06-12 12:00', '2041-06-12 12:15', '2041-06-12 12:30', '2041-06-12 12:45'],
            ['article' => ['2041-06-12 12:30']]
        ];

        // the run of 12:15 failed, or the cron didn't start it: the window of 12:30 began at 12:15
        yield 'a run failed' => [
            ['article' => '2041-06-12 12:05'],
            ['2041-06-12 12:00', '2041-06-12 12:30', '2041-06-12 12:45'],
            ['article' => ['2041-06-12 12:30']]
        ];

        // the last run of the day took up to 23:45, the first of the next one began at midnight
        yield 'published after the last run of the day' => [
            ['evening' => '2041-06-12 23:40', 'gap' => '2041-06-12 23:50', 'night' => '2041-06-13 06:30'],
            ['2041-06-12 23:30', '2041-06-12 23:45', '2041-06-13 08:00', '2041-06-13 08:15'],
            ['evening' => ['2041-06-12 23:45'], 'gap' => ['2041-06-13 08:00'], 'night' => ['2041-06-13 08:00']]
        ];

        // 2041-03-31 has no 02:00-03:00: the 8 hours on the clock since midnight are 7, and the window began at 01:00
        yield 'the morning the clock goes forward' => [
            ['first-hour' => '2041-03-31 00:30', 'gap' => '2041-03-30 23:50', 'night' => '2041-03-31 06:30'],
            ['2041-03-30 23:30', '2041-03-30 23:45', '2041-03-31 08:00', '2041-03-31 08:15'],
            ['first-hour' => ['2041-03-31 08:00'], 'gap' => ['2041-03-31 08:00'], 'night' => ['2041-03-31 08:00']]
        ];

        // 2041-10-27 has 02:00-03:00 twice: the 8 hours on the clock since midnight are 9, and the window began at 23:00.
        // The article out at 23:50 is 9 hours and 10 minutes back on the timeline from 08:00: within the reach of a run
        yield 'the morning the clock goes back' => [
            ['evening' => '2041-10-26 23:05', 'last-run' => '2041-10-26 23:40', 'gap' => '2041-10-26 23:50', 'night' => '2041-10-27 06:30'],
            ['2041-10-26 23:00', '2041-10-26 23:15', '2041-10-26 23:30', '2041-10-26 23:45', '2041-10-27 08:00', '2041-10-27 08:15'],
            [
                'evening' => ['2041-10-26 23:15'], 'last-run' => ['2041-10-26 23:45'],
                'gap' => ['2041-10-27 08:00'], 'night' => ['2041-10-27 08:00']
            ]
        ];
    }


    #[DataProvider('articleScenarioProvider')]
    public function testAnArticleIsSharedOnceByTheFirstRunAfterItIsOut(array $articles, array $runs, array $expectedSharedAt) : void
    {
        $markers = array_map($this->publishArticle(...), $articles);

        foreach($runs as $time) {

            static::mockTime( new DateTimeImmutable($time) );
            $this->runShareOnSocial();
        }

        foreach($expectedSharedAt as $key => $times) {
            $this->assertSame($times, $this->sharedAt($markers[$key]), "The article '$key', out at " . $articles[$key]);
        }
    }


    public function testTheFirstRunWithoutARecordOfTheArticlesTakesTheLastIntervalOnly() : void
    {
        // what the runs before this record existed have already shared: [12:00, 12:15) was the last window
        $sharedBefore   = $this->publishArticle('2041-06-12 12:05');
        $new            = $this->publishArticle('2041-06-12 12:20');
        // out while the run of 12:45 fails: the first run's record has to bring it
        $late           = $this->publishArticle('2041-06-12 12:40');

        // the file as the runs with a record of the videos only leave it
        new Filesystem()->dumpFile($this->stateFilePath,
            json_encode([ShareOnSocialCommand::STATE_VIDEOS_SHARED_UNTIL => '2041-06-12T12:15:00+02:00'], JSON_THROW_ON_ERROR)
        );

        static::mockTime( new DateTimeImmutable('2041-06-12 12:30') );
        $this->runShareOnSocial();

        $this->assertSame([], $this->sharedAt($sharedBefore));
        $this->assertSame(['2041-06-12 12:30'], $this->sharedAt($new));
        $this->assertSame(
            ['publishedAt' => '2041-06-12T12:20:00+02:00', 'id' => $this->articleIds[$new]],
            $this->readState()[ShareOnSocialCommand::STATE_ARTICLES_SHARED_UNTIL]
        );
        $this->assertSame('2041-06-12T12:15:00+02:00', $this->readState()[ShareOnSocialCommand::STATE_VIDEOS_SHARED_UNTIL]);

        static::mockTime( new DateTimeImmutable('2041-06-12 13:00') );
        $this->runShareOnSocial();

        $this->assertSame(['2041-06-12 13:00'], $this->sharedAt($late));
        $this->assertSame(['2041-06-12 12:30'], $this->sharedAt($new));
    }


    public function testTheFirstRunOfTheDayWithoutARecordTakesTheArticlesSinceMidnight() : void
    {
        // shared by the last run of the day before, as any article out before 23:45
        $sharedBefore   = $this->publishArticle('2041-06-12 23:40');
        $night          = $this->publishArticle('2041-06-13 00:10');

        static::mockTime( new DateTimeImmutable('2041-06-13 08:00') );
        $this->runShareOnSocial();

        $this->assertSame([], $this->sharedAt($sharedBefore));
        $this->assertSame(['2041-06-13 08:00'], $this->sharedAt($night));
    }


    /** [the publication times of the two articles, the first inserted first (a lower ID); the article the run dies on] */
    public static function crashProvider() : array
    {
        return [
            'two articles, the run dies on the first'                   => [['2041-06-12 12:03', '2041-06-12 12:07'], 0],
            'two articles out at the same time, it dies on the first'   => [['2041-06-12 12:05', '2041-06-12 12:05'], 0],
            'two articles out at the same time, it dies on the second'  => [['2041-06-12 12:05', '2041-06-12 12:05'], 1],
        ];
    }


    /**
     * A record of the time alone, with two articles out at the same time and a run that dies on the first: the next run
     * would lose the second (taking the articles out after the record) or share the first again (from the record on)
     */
    #[DataProvider('crashProvider')]
    public function testARunThatDiesBetweenTwoArticlesLeavesTheSecondToTheNextRun(array $publishedAt, int $diesOn) : void
    {
        $markers = array_map($this->publishArticle(...), $publishedAt);
        $this->assertLessThan($this->articleIds[$markers[1]], $this->articleIds[$markers[0]], "Fixture: the IDs aren't in order");

        static::mockTime( new DateTimeImmutable('2041-06-12 12:00') );
        $this->runShareOnSocial();

        // each service catches its own exceptions: an Error stops the whole run, after Telegram, Facebook and X
        $this->linkedInFailure  = new \Error("Test: the run dies while sharing");
        $this->linkedInFailsOn  = $markers[$diesOn];
        static::mockTime( new DateTimeImmutable('2041-06-12 12:15') );

        try {
            $this->runShareOnSocial();
            $this->fail("The run should have died on LinkedIn");

        } catch(\Error $ex) {
            $this->assertSame("Test: the run dies while sharing", $ex->getMessage());
        }

        $this->linkedInFailure = $this->linkedInFailsOn = null;
        foreach(['2041-06-12 12:30', '2041-06-12 12:45'] as $time) {

            static::mockTime( new DateTimeImmutable($time) );
            $this->runShareOnSocial();
        }

        $this->assertSame(['2041-06-12 12:15'], $this->sharedAt($markers[$diesOn]),
            "An article is recorded before it's shared: on Telegram once, never twice");

        $other = 1 - $diesOn;
        $this->assertSame([$other < $diesOn ? '2041-06-12 12:15' : '2041-06-12 12:30'], $this->sharedAt($markers[$other]),
            "The other article goes out once: with the run that died if it came first, with the next run if it came after");
    }


    public function testARecordWithAnotherOffsetIsReadAsTheSameInstant() : void
    {
        $before = $this->publishArticle('2041-06-12 12:03');
        $after  = $this->publishArticle('2041-06-12 12:07');

        // 12:05 in Rome (UTC+2 in June), as another clock would write it: publishedAt holds Rome's wall clock
        new Filesystem()->dumpFile($this->stateFilePath, json_encode([
            ShareOnSocialCommand::STATE_ARTICLES_SHARED_UNTIL => ['publishedAt' => '2041-06-12T10:05:00+00:00', 'id' => 0]
        ], JSON_THROW_ON_ERROR));

        static::mockTime( new DateTimeImmutable('2041-06-12 12:15') );
        $this->runShareOnSocial();

        $this->assertSame([], $this->sharedAt($before));
        $this->assertSame(['2041-06-12 12:15'], $this->sharedAt($after));
    }


    public function testARunReachesBackTwelveHoursAtMost() : void
    {
        // the cron is down from the run of 2041-06-12 12:00 to the one of 2041-06-14 12:00 (an old file restored is the
        // same: a record far back)
        $old    = $this->publishArticle('2041-06-13 23:50');
        $recent = $this->publishArticle('2041-06-14 00:10');

        static::mockTime( new DateTimeImmutable('2041-06-12 12:00') );
        $this->runShareOnSocial();

        static::mockTime( new DateTimeImmutable('2041-06-14 12:00') );
        $this->runShareOnSocial();

        $this->assertSame([], $this->sharedAt($old), "An article out more than 12 hours ago is stale for the channels");
        $this->assertSame(['2041-06-14 12:00'], $this->sharedAt($recent), "...one out since, never shared, goes out");
    }


    public function testTheArticlesOfARunGoToIndexNowInOneRequest() : void
    {
        $first  = $this->publishArticle('2041-06-12 12:05');
        $second = $this->publishArticle('2041-06-12 12:10');

        // the new video goes out with them: YouTube's address, not ours
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:15', 'run'],
            ['2041-06-12 12:30', 'run'],
        ]);

        $this->assertCount(1, $this->indexNowRequests, "One request, from the run that shared the articles: none from the runs with nothing new");
        $request = $this->indexNowRequests[0];
        $this->assertSame('2041-06-12 12:15', $request['at']);
        $this->assertSame('POST', $request['method']);
        $this->assertSame(IndexNow::ENDPOINT, $request['url']);

        $urls = $request['json']['urlList'];
        $this->assertCount(2, $urls, "The two articles, and not the video");
        $this->assertStringContainsString($first, $urls[0]);
        $this->assertStringContainsString($second, $urls[1]);

        // the key the site serves, at its root, on the host of the articles
        $host = parse_url($urls[0], PHP_URL_HOST);
        $this->assertSame($host, $request['json']['host']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $request['json']['key']);
        $this->assertSame("https://$host/" . $request['json']['key'] . '.txt', $request['json']['keyLocation']);

        $this->assertSame(['2041-06-12 12:15'], $this->sharedAt($first), "The social networks get the articles as before");
    }


    /** its page says noindex (SeoNewsTest) */
    public function testANewsletterGoesToTheSocialNetworksAndNotToIndexNow() : void
    {
        $newsletter = $this->publishArticle('2041-06-12 12:05', Newsletter::TITLE);
        $article    = $this->publishArticle('2041-06-12 12:10');

        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:15', 'run'],
        ]);

        $this->assertSame(['2041-06-12 12:15'], $this->sharedAt($newsletter));
        $this->assertCount(1, $this->indexNowRequests);
        $this->assertCount(1, $this->getIndexNowUrls(0), "The article, and not the newsletter");
        $this->assertStringContainsString($article, $this->getIndexNowUrls(0)[0]);
    }


    public function testIndexNowFollowsTheOptionsAndProductionOnly() : void
    {
        $article = $this->publishArticle('2041-06-12 12:05');

        // neither --dry-run nor --service move the record: the article stays for the next runs
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:15', 'dry-run'],
            ['2041-06-12 12:20', 'telegram-only'],
        ]);
        $this->assertSame([], $this->indexNowRequests, "Neither a dry run nor a run limited to Telegram submits to IndexNow");

        static::mockTime( new DateTimeImmutable('2041-06-12 12:25') );
        $this->runShareOnSocial(['--service' => [IndexNow::SERVICE_NAME]]);
        $this->assertCount(1, $this->indexNowRequests, "--service=" . IndexNow::SERVICE_NAME . " submits to IndexNow alone");
        $this->assertStringContainsString($article, implode(' ', $this->getIndexNowUrls(0)));
        $this->assertSame(['2041-06-12 12:20'], $this->sharedAt($article), "... and posts nothing");

        // off production a run with nothing new shares random articles, which aren't submitted
        static::mockTime( new DateTimeImmutable('2041-06-12 12:30') );
        $this->runShareOnSocial(['--id' => $this->articleIds[$article]], $this->getTestParameters());
        $this->assertCount(1, $this->indexNowRequests, "Only production submits: the engines can't reach another environment");
    }


    public function testAnIndexNowFailureIsReportedAndTheRunGoesOn() : void
    {
        $this->indexNowStatus = 422;
        $article = $this->publishArticle('2041-06-12 12:05');

        // the 12:15 run would read the list cached at 12:00, without the video: the 12:30 one gets both
        $this->play([
            ['2041-06-12 12:00', 'run'],
            ['2041-06-12 12:05', 'publish'],
            ['2041-06-12 12:30', 'run'],
            ['2041-06-12 12:45', 'run'],
        ]);

        $this->assertSame(['2041-06-12 12:30'], $this->sharedAt($article), "The article goes out on the social networks anyway, once");
        $this->assertSame(['2041-06-12 12:30'], $this->sharedAt(self::NEW_VIDEO_URL), "The run goes on to the videos");
        $this->assertCount(1, $this->indexNowRequests, "Sent once: an engine that refused isn't asked again on the next runs");

        $alerts = array_filter($this->posted, fn(array $post) => $post['service'] == 'telegram-errors' && str_contains($post['text'], 'IndexNow'));
        $this->assertCount(1, $alerts, "The refusal reaches the errors channel");
        $this->assertStringContainsString('422', (string)current($alerts)['text']);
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


    /** the posts on Facebook with an article's marker or ID in them: how each went there, and its text */
    private function facebookPosts(string $marker) : array
    {
        return
            array_values(array_filter($this->posted, fn(array $post) =>
                str_starts_with($post['service'], 'facebook') &&
                ( str_contains($post['text'], $marker) || str_ends_with($post['text'], '-' . $this->articleIds[$marker]) )
            ));
    }


    /** the addresses IndexNow got in its $n-th request (a run reads the property again: an assertion's narrowing can't) */
    private function getIndexNowUrls(int $n) : array
    {
        return $this->indexNowRequests[$n]['json']['urlList'] ?? [];
    }


    /** the times (Y-m-d H:i) at which the URL (or an article's marker, in its title and URL) was posted on Telegram */
    private function sharedAt(string $url) : array
    {
        $posts = array_filter($this->posted, fn(array $post) => $post['service'] == 'telegram' && str_contains($post['text'], $url));
        return array_column($posts, 'at');
    }


    /**
     * A published article out at $publishedAt (scheduled, while the clock is before it), with a marker in its title: a
     * row in the transaction tearDown() rolls back, so no other connection ever sees it. Written straight to the table:
     * an ArticleEditor would also index it in Meilisearch, which the rollback doesn't reach
     */
    private function publishArticle(string $publishedAt, string $title = 'ShareOnSocialTest') : string
    {
        $connection = static::getEntityManager()->getConnection();

        if( !$connection->isTransactionActive() ) {
            $connection->beginTransaction();
        }

        $marker = 'tlisostest' . bin2hex( random_bytes(6) );
        $time   = new DateTimeImmutable($publishedAt)->format('Y-m-d H:i:s');

        $connection->insert('article', [
            'title'             => "$title $marker",
            'format'            => ArticleFormat::NEWS->value,
            'publishing_status' => PublishingStatus::PUBLISHED->value,
            'published_at'      => $time,
            'created_at'        => $time,
            'updated_at'        => $time
        ]);

        $this->articleIds[$marker] = (int)$connection->lastInsertId();
        return $marker;
    }


    private function readState() : array
    {
        return json_decode((string)file_get_contents($this->stateFilePath), true, 512, JSON_THROW_ON_ERROR);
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
        $facebook->method('sendImage')->willReturnCallback(function(string $imageUrl, ?string $caption) {
            $this->posted[] = [
                'service' => 'facebook-photo', 'at' => now()->format('Y-m-d H:i'), 'text' => (string)$caption, 'image' => $imageUrl
            ];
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
        $linkedIn->method('sendUrlWithAttachedImage')->willReturnCallback(function(string $title, string $url) use($fxPost) {

            if( !empty($this->linkedInFailure) && ( empty($this->linkedInFailsOn) || str_contains($title, $this->linkedInFailsOn) ) ) {
                throw $this->linkedInFailure;
            }

            $fxPost('linkedin', $url);
            return 'urn:li:share:1';
        });
        $linkedIn->method('buildNewMessageUrl')->willReturn('https://www.linkedin.com/feed/update/urn:li:share:1');

        // the real service, on a client that writes down what it's sent: nothing reaches the endpoint
        $router = static::getService('router.default');
        if( !$router instanceof UrlGeneratorInterface ) {
            $this->fail("The router can't build the key's address");
        }

        $indexNow = new IndexNow(
            new MockHttpClient(function(string $method, string $url, array $options) : MockResponse {

                $this->indexNowRequests[] = [
                    'at'        => now()->format('Y-m-d H:i'),
                    'method'    => $method,
                    'url'       => $url,
                    'json'      => json_decode((string)$options['body'], true, 512, JSON_THROW_ON_ERROR)
                ];

                return new MockResponse('', ['http_code' => $this->indexNowStatus]);
            }),
            $router, 'ShareOnSocialTest'
        );

        // every service the command talks to is a stub: a new one must be too
        return new ShareOnSocialCommand(
            static::getEntityManager(), $parameters, static::getFactory()->createArticleCollection(), $this->youTube,
            $telegram, $facebook, $twitter, $linkedIn, $indexNow, $this->stateFilePath
        );
    }


    /** the real service, on an array cache that follows the clock, with an API that answers with $this->channel */
    private function buildYouTubeChannelApi() : YouTubeChannelApi
    {
        // the shapes of the real API (playlistItems.list, 2026-11-29): its errors, and only the parts asked for
        $fxError = fn(int $code, string $reason, string $message) : MockResponse =>
            new MockResponse(json_encode(['error' => [
                'code' => $code, 'message' => $message, 'errors' => [['message' => $message, 'domain' => 'youtube.quota', 'reason' => $reason]]
            ]], JSON_THROW_ON_ERROR), ['http_code' => $code]);

        $fxApiTime = fn(DateTimeImmutable $time) : string => $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        $httpClient = new MockHttpClient(function(string $method, string $url) use($fxError, $fxApiTime) : MockResponse {

            $this->apiCalls++;

            if($this->apiIsDown) {
                return $fxError(403, 'quotaExceeded', 'The request cannot be completed because you have exceeded your quota.');
            }

            parse_str((string)parse_url($url, PHP_URL_QUERY), $arrQuery);

            // the channel's uploads playlist, its ID with UU in place of UC
            if( parse_url($url, PHP_URL_PATH) != '/youtube/v3/playlistItems' || ($arrQuery['playlistId'] ?? null) != 'UUShareOnSocialTest' ) {
                return $fxError(404, 'playlistNotFound', 'The playlist identified with the request\'s playlistId parameter cannot be found.');
            }

            $arrParts = explode(',', (string)$arrQuery['part']);
            $arrPublished = array_filter($this->channel, fn(DateTimeImmutable $publishedAt) => $publishedAt <= now());
            arsort($arrPublished);

            $items = [];
            foreach( array_slice($arrPublished, 0, (int)$arrQuery['maxResults'], true) as $videoId => $publishedAt ) {

                $items[] = array_intersect_key([
                    'kind'      => 'youtube#playlistItem',
                    'id'        => base64_encode("UUShareOnSocialTest.$videoId"),
                    'snippet'   => [
                        'publishedAt'   => $fxApiTime( $this->addedToPlaylistAt[$videoId] ?? $publishedAt ),
                        'title'         => "Video $videoId",
                        'description'   => '',
                        'thumbnails'    => [
                            'medium'    => ['url' => "https://i.ytimg.com/vi/$videoId/mqdefault.jpg"],
                            'high'      => ['url' => "https://i.ytimg.com/vi/$videoId/hqdefault.jpg"]
                        ],
                        'playlistId'    => 'UUShareOnSocialTest',
                        'position'      => count($items),
                        'resourceId'    => ['kind' => 'youtube#video', 'videoId' => $videoId]
                    ],
                    'contentDetails'    => ['videoId' => $videoId, 'videoPublishedAt' => $fxApiTime($publishedAt)],
                    'status'            => ['privacyStatus' => $this->privacy[$videoId] ?? 'public']
                ], array_flip(['kind', 'id', ...$arrParts]));
            }

            return new MockResponse(json_encode(['kind' => 'youtube#playlistItemListResponse', 'items' => $items], JSON_THROW_ON_ERROR));
        });

        // the stored responses go to the work dir, never to the project's var/
        $projectDir = new ProjectDir( new ContainerBag( new Container( new ParameterBag(['kernel.project_dir' => $this->workDir]) ) ) );

        return new YouTubeChannelApi(
            ['apiKey' => 'no-key', 'channelId' => 'UCShareOnSocialTest'], $httpClient,
            new TagAwareAdapter( new ArrayAdapter(clock: new Clock()) ), $projectDir,
            // in production the list comes from the cache; elsewhere from a stored response, which would hide it
            new ParameterBag(['kernel.environment' => 'prod']),
            // ShareOnSocial asks for the public videos only
            $this->createStub(YouTubeOAuth::class), new NullLogger()
        );
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        // the record's folder a test made read-only
        chmod($this->workDir . DIRECTORY_SEPARATOR . 'var', 0755);
        new Filesystem()->remove($this->workDir);
        $this->channel = $this->privacy = $this->addedToPlaylistAt = $this->posted = $this->articleIds = [];
        parent::tearDown();
    }
}
