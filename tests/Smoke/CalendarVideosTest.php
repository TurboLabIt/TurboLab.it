<?php
namespace App\Tests\Smoke;

use App\Security\phpBBCookiesAuthenticator;
use App\Service\User;
use App\Service\YouTubeChannelApi;
use App\Service\YouTubeOAuth;
use App\Tests\BaseT;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use stdClass;
use Stringable;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * The YouTube videos of /calendario: the public ones, which the API key reads, and the scheduled ones, which only the
 * owner of the channel can (YouTubeOAuth), once an administrator has authorized the site from /setup/youtube/auth/.
 *
 * Google and YouTube are a MockHttpClient with the shapes of their APIs: nothing reaches them, and what the code sends is
 * checked. The refresh token goes in a folder of each test's own, never in the project's var/. Logged in through forged
 * phpBB cookies, as in UpcomingArticleTest: a KernelBrowser login doesn't reach the stateless firewall
 */
class CalendarVideosTest extends BaseT
{
    private const string CHANNEL_ID                 = 'UCCalendarVideosTest';
    private const string API_KEY                    = 'the-api-key';
    private const string CODE                       = 'the-code';
    private const string REFRESH_TOKEN              = 'the-refresh-token';
    private const string ACCESS_TOKEN               = 'the-access-token';
    private const string CALLBACK_PATH              = '/setup/youtube/auth/code-return-to/';
    private const string FAKE_PHPBB_RAW_KEY_PREFIX  = 'tli-test-calendar-videos-';

    // more than a page of playlistItems.list, which gives 50 at most
    private const int PUBLIC_VIDEOS = 60;

    // [length, width of the player, its height, upload date]: the public videos that aren't the usual 10 minutes in 16:9.
    // 55 is past the 50 that videos.list takes at a time
    private const array PUBLIC_VIDEOS_OF_INTEREST = [
        'tliPublic01' => ['PT29S',  '1000', '1778', '2026-06-29T12:00:00Z'],
        'tliPublic02' => ['PT3M',   '1000', '1000', '2026-06-28T12:00:00Z'],
        'tliPublic03' => ['PT3M1S', '1000', '1778', '2026-06-27T12:00:00Z'],
        'tliPublic04' => ['PT29S',  '1000', '563',  '2026-06-26T12:00:00Z'],
        'tliPublic05' => ['PT29S',  null,   null,   '2026-06-25T12:00:00Z'],
        'tliPublic06' => ['PT1M16S','1000', '1778', '2024-10-14T23:59:59Z'],
        'tliPublic07' => ['PT1M',   '1000', '1778', '2024-10-14T23:59:59Z'],
        'tliPublic08' => ['PT1M16S','1000', '1778', '2024-10-15T00:00:00Z'],
        'tliPublic09' => ['P0D',    '1000', '563',  '2026-06-21T12:00:00Z'],
        'tliPublic55' => ['PT29S',  '1000', '1778', '2026-05-06T12:00:00Z']
    ];

    private const array PUBLIC_SHORTS = ['tliPublic01', 'tliPublic02', 'tliPublic07', 'tliPublic08', 'tliPublic55'];

    private string $workDir;
    private ArrayAdapter $cache;

    // what Google and YouTube answer, and what they were asked
    private array $arrChannelIds    = [self::CHANNEL_ID];
    private bool $tokenIsRevoked    = false;
    private bool $tokenServiceIsDown= false;
    private bool $youTubeIsDown     = false;
    private bool $videosListIsDown  = false;
    private bool $scheduledIsAShort = false;
    private array $arrRequests      = [];
    private array $arrLoggedErrors  = [];
    private array $arrForgedUserIds = [];

    private bool $isConfigured      = true;
    private array $arrCookies       = [];


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();
        $this->cache    = new ArrayAdapter();
        $this->workDir  = sys_get_temp_dir() . '/' . uniqid('tli-test-calendar-videos-');
        new Filesystem()->mkdir($this->workDir . '/var');
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🎬 The list of the videos ***">
    public function testWithoutAuthorizationThePublicVideosOfEveryPage() : void
    {
        $arrVideos = $this->buildYouTubeChannelApi()->getAllVideos();

        $this->assertCount(self::PUBLIC_VIDEOS, $arrVideos);
        $this->assertNewestFirst($arrVideos);

        // 12:00 UTC, on Rome's wall clock
        $this->assertSame('Video 0 & "altro"', $arrVideos[0]->title);
        $this->assertSame('https://www.youtube.com/watch?v=tliPublic00', $arrVideos[0]->url);
        $this->assertSame('2026-06-30 14:00', $arrVideos[0]->publishedAt->format('Y-m-d H:i'));

        // the two pages, then what tells the Shorts, with the API key, and nothing else
        $this->assertSame(['playlistItems', 'playlistItems', 'videos', 'videos'], array_column($this->arrRequests, 'method'));
        $this->assertSame(array_fill(0, 4, self::API_KEY), array_column($this->arrRequests, 'key'));
        $this->assertSame(array_fill(0, 4, null), array_column($this->arrRequests, 'bearer'));
        $this->assertSame([], $this->arrLoggedErrors);
    }


    public function testTheShortsAreToldFromTheOtherVideos() : void
    {
        $arrVideos  = $this->buildYouTubeChannelApi()->getAllVideos();
        $arrShorts  = array_filter($arrVideos, fn(stdClass $video) => $video->isShort);

        $this->assertSame(self::PUBLIC_SHORTS, array_column($arrShorts, 'id'));
    }


    public static function scheduledVideoProvider() : array
    {
        return ['a Short' => [true], 'a full-length video' => [false]];
    }


    #[DataProvider('scheduledVideoProvider')]
    public function testAScheduledShortToo(bool $isShort) : void
    {
        $this->authorize();
        $this->scheduledIsAShort = $isShort;
        $arrVideos = $this->buildYouTubeChannelApi()->getAllVideos();

        $this->assertSame('In programma', $arrVideos[0]->title);
        $this->assertSame($isShort, $arrVideos[0]->isShort);
    }


    public function testWithoutTheShortsTheVideosStay() : void
    {
        $this->videosListIsDown = true;
        $arrVideos = $this->buildYouTubeChannelApi()->getAllVideos();

        $this->assertCount(self::PUBLIC_VIDEOS, $arrVideos);
        $this->assertSame([false], array_values( array_unique( array_column($arrVideos, 'isShort') ) ));

        $this->assertCount(1, $this->arrLoggedErrors);
        $this->assertStringContainsString('Shorts', $this->arrLoggedErrors[0]);
    }


    public function testWithTheAuthorizationTheScheduledOnesToo() : void
    {
        $this->authorize();
        $arrVideos = $this->buildYouTubeChannelApi()->getAllVideos();

        $this->assertCount(self::PUBLIC_VIDEOS + 1, $arrVideos);
        $this->assertNewestFirst($arrVideos);
        $this->assertCount(self::PUBLIC_VIDEOS + 1, array_unique( array_column($arrVideos, 'title') ), "A video is listed twice");

        // private until it comes out: no address. In winter Rome is one hour ahead of UTC
        $this->assertSame('In programma', $arrVideos[0]->title);
        $this->assertNull($arrVideos[0]->url);
        $this->assertSame('2036-12-24 16:30', $arrVideos[0]->publishedAt->format('Y-m-d H:i'));

        // what the owner keeps for themselves stays so
        foreach(['Privato', 'Non in elenco'] as $title) {
            $this->assertNotContains($title, array_column($arrVideos, 'title'));
        }

        // as the owner, never with the key of another Google project beside the token
        $this->assertSame(
            ['token', 'playlistItems', 'playlistItems', 'videos', 'videos', 'videos'], array_column($this->arrRequests, 'method')
        );
        $this->assertSame([null, null, null, self::API_KEY, self::API_KEY, null], array_column($this->arrRequests, 'key'));
        $this->assertSame(
            [null, self::ACCESS_TOKEN, self::ACCESS_TOKEN, null, null, self::ACCESS_TOKEN], array_column($this->arrRequests, 'bearer')
        );

        // only the private ones are worth a question
        $this->assertSame('tliPrivate0,tliSchedul0', $this->arrRequests[5]['params']['id']);
    }


    public function testTheListIsCachedUntilItIsForgotten() : void
    {
        $youTube = $this->buildYouTubeChannelApi();
        $youTube->getAllVideos();
        $youTube->getAllVideos();
        $this->assertCount(4, $this->arrRequests);

        $this->authorize();
        $this->assertCount(self::PUBLIC_VIDEOS, $youTube->getAllVideos());
        $this->assertCount(self::PUBLIC_VIDEOS + 1, $youTube->forgetAllVideos()->getAllVideos());
    }


    public function testARevokedAuthorizationLeavesThePublicVideosAndIsAskedForAgain() : void
    {
        $this->authorize();
        $this->tokenIsRevoked = true;

        $this->assertCount(self::PUBLIC_VIDEOS, $this->buildYouTubeChannelApi()->getAllVideos());
        $this->assertFalse($this->buildOAuth()->isAuthorized(), "A token Google refuses for good is still taken for good");

        $this->assertCount(1, $this->arrLoggedErrors);
        $this->assertStringContainsString('invalid_grant', $this->arrLoggedErrors[0]);
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, $this->arrLoggedErrors[0]);
    }


    public function testAFailureOfGooglesKeepsTheAuthorization() : void
    {
        $this->authorize();
        $this->tokenServiceIsDown = true;

        $this->assertCount(self::PUBLIC_VIDEOS, $this->buildYouTubeChannelApi()->getAllVideos());
        $this->assertTrue($this->buildOAuth()->isAuthorized());
        $this->assertCount(1, $this->arrLoggedErrors);
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 📅 The calendar ***">
    public function testTheCalendarGetsTheVideos() : void
    {
        $this->authorize();
        $this->bootWithYouTube();

        // a visitor: the scheduled ones are for everyone, as the articles still to come out
        $videosUrl = $this->get('/calendario')->filter('#calendar')->attr('data-videos-loading-url');
        $this->assertSame('/calendario/video', $videosUrl);

        $this->get($videosUrl);
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());

        $arrEvents = json_decode((string)static::$client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(self::PUBLIC_VIDEOS + 1, $arrEvents);

        $this->assertSame(
            ['title' => 'In programma', 'start' => '2036-12-24 16:30', 'className' => 'tli-calendar-video'], $arrEvents[0]
        );
        $this->assertSame([
            'title' => 'Video 0 & "altro"', 'start' => '2026-06-30 14:00', 'className' => 'tli-calendar-video',
            'url' => 'https://www.youtube.com/watch?v=tliPublic00'
        ], $arrEvents[1]);
        $this->assertSame([
            'title' => 'Video 1 & "altro"', 'start' => '2026-06-29 14:00', 'className' => 'tli-calendar-short',
            'url' => 'https://www.youtube.com/watch?v=tliPublic01'
        ], $arrEvents[2]);
    }


    public function testAnAdministratorEditsTheVideosInYouTubeStudio() : void
    {
        $this->authorize();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);
        $arrEvents = $this->fetchVideoEvents();

        $this->assertCount(self::PUBLIC_VIDEOS + 1, $arrEvents);
        $this->assertSame([
            'title' => 'In programma', 'start' => '2036-12-24 16:30', 'className' => 'tli-calendar-video',
            'url' => 'https://studio.youtube.com/video/tliSchedul0/edit'
        ], $arrEvents[0]);
        $this->assertSame([
            'title' => 'Video 0 & "altro"', 'start' => '2026-06-30 14:00', 'className' => 'tli-calendar-video',
            'url' => 'https://studio.youtube.com/video/tliPublic00/edit'
        ], $arrEvents[1]);

        foreach($arrEvents as $event) {
            $this->assertStringStartsWith('https://studio.youtube.com/video/', $event['url']);
        }
    }


    public static function whoWatchesTheVideosProvider() : array
    {
        return [
            'a visitor'             => [null],
            'a registered user'     => ['tester'],
            // the staff edits every article, but the channel is the administrators'
            'a member of the staff' => ['editor']
        ];
    }


    #[DataProvider('whoWatchesTheVideosProvider')]
    public function testWhoIsNoAdministratorWatchesThemOnYouTube(?string $who) : void
    {
        $this->authorize();
        $who === null ? $this->bootWithYouTube() : $this->loginWithForgedPhpBBCookies( $who === 'editor' ? $this->findEditorWhoIsNoAdministrator() : User::ID_TESTER );
        $arrEvents = $this->fetchVideoEvents();

        $this->assertSame(
            ['title' => 'In programma', 'start' => '2036-12-24 16:30', 'className' => 'tli-calendar-video'], $arrEvents[0]
        );
        $this->assertSame('https://www.youtube.com/watch?v=tliPublic00', $arrEvents[1]['url']);

        // the scheduled one is private: not even its ID
        $content = (string)static::$client->getResponse()->getContent();
        $this->assertStringNotContainsString('tliSchedul0', $content);
        $this->assertStringNotContainsString('studio.youtube.com', $content);
    }


    public function testTheCalendarStaysUpWhenYouTubeFails() : void
    {
        $this->youTubeIsDown = true;
        $this->bootWithYouTube();

        $this->get('/calendario');
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());

        $this->get('/calendario/video');
        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, static::$client->getResponse()->getStatusCode());
        $this->assertSame('[]', static::$client->getResponse()->getContent());
    }


    public function testOnlyAnAdministratorIsAskedToAuthorizeAndOnlyWhenItServes() : void
    {
        $this->bootWithYouTube();
        $this->assertCount(0, $this->findTheRequestToAuthorize(), "A visitor is asked to authorize the site on YouTube");

        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);
        $this->assertCount(0, $this->findTheRequestToAuthorize(), "A registered user is asked to authorize the site on YouTube");

        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);
        $this->assertCount(1, $this->findTheRequestToAuthorize());

        $this->authorize();
        $this->assertCount(0, $this->findTheRequestToAuthorize());

        new Filesystem()->remove($this->workDir . '/var/' . YouTubeOAuth::TOKEN_FILE);
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN, false);
        $this->assertCount(0, $this->findTheRequestToAuthorize(), "There is no OAuth client to authorize");
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🔑 The authorization ***">
    public function testTheAdministratorAuthorizesTheSite() : void
    {
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        // the list without the scheduled videos is in cache
        $this->get('/calendario/video');
        $this->assertStringNotContainsString('In programma', (string)static::$client->getResponse()->getContent());

        $arrParams = $this->startTheAuthorization();

        $this->assertSame('client-id', $arrParams['client_id']);
        $this->assertSame('https://www.googleapis.com/auth/youtube.readonly', $arrParams['scope']);
        $this->assertSame('code', $arrParams['response_type']);
        $this->assertSame('offline', $arrParams['access_type']);
        $this->assertSame('consent', $arrParams['prompt']);
        $this->assertSame('https://' . $_ENV["APP_SITE_DOMAIN"] . self::CALLBACK_PATH, $arrParams['redirect_uri']);

        $this->arrRequests = [];
        $this->get(self::CALLBACK_PATH, ['code' => self::CODE, 'state' => $arrParams['state']]);
        $this->assertResponseRedirects('/calendario');

        $this->assertSame(['token', 'channels'], array_column($this->arrRequests, 'method'));
        $this->assertSame([
            'grant_type'    => 'authorization_code', 'code' => self::CODE, 'redirect_uri' => $arrParams['redirect_uri'],
            'client_id'     => 'client-id', 'client_secret' => 'client-secret'
        ], $this->arrRequests[0]['params']);

        $this->assertTrue($this->buildOAuth()->isAuthorized());

        $this->get('/calendario/video');
        $this->assertStringContainsString('In programma', (string)static::$client->getResponse()->getContent());

        // the same answer again: its state was good once
        $this->arrRequests = [];
        $this->get(self::CALLBACK_PATH, ['code' => self::CODE, 'state' => $arrParams['state']]);
        $this->assertRefusedBeforeAskingGoogle();
    }


    public function testTheAuthorizationIsForTheWebServerOnly() : void
    {
        $filePath = $this->workDir . '/var/' . YouTubeOAuth::TOKEN_FILE;

        // the second time over the first one, as when it is given again
        foreach(['first', 'again'] as $time) {

            $this->authorize();
            clearstatcache();
            $this->assertSame('0600', substr(sprintf('%o', fileperms($filePath)), -4), $time);
            $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($filePath))), -4), $time);
            $this->assertSame([basename($filePath)], array_values( array_diff((array)scandir(dirname($filePath)), ['.', '..']) ), $time);
        }
    }


    public static function wrongAnswerProvider() : array
    {
        return [
            'another state'     => [['code' => self::CODE, 'state' => 'abc']],
            'an empty state'    => [['code' => self::CODE, 'state' => '']],
            'no state'          => [['code' => self::CODE]],
            'refused on Google' => [['error' => 'access_denied'], true]
        ];
    }


    #[DataProvider('wrongAnswerProvider')]
    public function testAnAnswerWithoutItsStateOrCodeIsRefused(array $arrAnswer, bool $withItsState = false) : void
    {
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);
        $arrParams = $this->startTheAuthorization();

        $this->get(self::CALLBACK_PATH, $arrAnswer + ( $withItsState ? ['state' => $arrParams['state']] : [] ));
        $this->assertRefusedBeforeAskingGoogle();
        $this->assertFalse($this->buildOAuth()->isAuthorized());
    }


    public function testAnAnswerNobodyAskedForIsRefused() : void
    {
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        foreach([[], ['state' => '']] as $arrState) {
            $this->get(self::CALLBACK_PATH, ['code' => self::CODE] + $arrState);
            $this->assertRefusedBeforeAskingGoogle();
        }
    }


    public function testAnotherChannelIsRefused() : void
    {
        $this->arrChannelIds = ['UCsomeoneElse'];
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);
        $arrParams = $this->startTheAuthorization();

        $this->get(self::CALLBACK_PATH, ['code' => self::CODE, 'state' => $arrParams['state']]);

        $this->assertSame(Response::HTTP_FORBIDDEN, static::$client->getResponse()->getStatusCode());
        $this->assertStringContainsString('UCsomeoneElse', (string)static::$client->getResponse()->getContent());
        $this->assertFalse($this->buildOAuth()->isAuthorized(), "The token of another channel is stored");
    }


    public static function whoIsNoAdministratorProvider() : array
    {
        return [
            'a visitor'         => [null, Response::HTTP_UNAUTHORIZED],
            'a registered user' => [User::ID_TESTER, Response::HTTP_FORBIDDEN]
        ];
    }


    #[DataProvider('whoIsNoAdministratorProvider')]
    public function testWhoIsNoAdministratorAuthorizesNothing(?int $userId, int $expectedStatusCode) : void
    {
        $this->bootWithYouTube();

        if( $userId !== null ) {
            $this->loginWithForgedPhpBBCookies($userId);
        }

        foreach(['/setup/youtube/auth/', self::CALLBACK_PATH . '?code=' . self::CODE . '&state=abc'] as $url) {

            $this->get($url);
            $this->assertSame($expectedStatusCode, static::$client->getResponse()->getStatusCode());
        }

        $this->assertSame([], $this->arrRequests);
    }


    public function testWithoutAnOAuthClientThereIsNothingToAuthorize() : void
    {
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN, false);

        $this->get('/setup/youtube/auth/');
        $this->assertSame(Response::HTTP_BAD_REQUEST, static::$client->getResponse()->getStatusCode());
        $this->assertStringContainsString('APP_YOUTUBE_OAUTH_CLIENT_ID', (string)static::$client->getResponse()->getContent());
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 👷 Assertions and helpers ***">
    private function assertNewestFirst(array $arrVideos) : void
    {
        $arrDates       = array_map(fn(stdClass $video) => $video->publishedAt->getTimestamp(), $arrVideos);
        $arrNewestFirst = $arrDates;
        rsort($arrNewestFirst);
        $this->assertSame($arrNewestFirst, $arrDates);
    }


    private function assertRefusedBeforeAskingGoogle() : void
    {
        $this->assertSame(Response::HTTP_BAD_REQUEST, static::$client->getResponse()->getStatusCode());
        $this->assertStringStartsWith('text/plain', (string)static::$client->getResponse()->headers->get('Content-Type'));
        $this->assertSame([], $this->arrRequests);
    }


    private function fetchVideoEvents() : array
    {
        $this->get('/calendario/video');
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());
        return json_decode((string)static::$client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }


    private function findTheRequestToAuthorize() : Crawler
    {
        $crawler = $this->get('/calendario');
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());
        $this->assertCount(1, $crawler->filter('#calendar'));

        return $crawler->filter('a[href="/setup/youtube/auth/"]');
    }


    // the administrator opens the page and is sent to Google: the parameters of that address
    private function startTheAuthorization() : array
    {
        $this->get('/setup/youtube/auth/');
        $this->assertSame(Response::HTTP_FOUND, static::$client->getResponse()->getStatusCode());

        $location = (string)static::$client->getResponse()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);

        parse_str((string)parse_url($location, PHP_URL_QUERY), $arrParams);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string)$arrParams['state']);
        return $arrParams;
    }


    // as YouTubeOAuth stores it
    private function authorize() : void
    {
        $this->buildOAuth()->authorize(self::CODE, 'https://turbolab.it' . self::CALLBACK_PATH);
        $this->arrRequests = [];
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 👷 Google, YouTube and the services on them ***">
    private function bootWithYouTube(bool $isConfigured = true) : void
    {
        $this->isConfigured = $isConfigured;
        $this->arrCookies   = [];
        $this->bootKernelWithYouTube();
    }


    // a kernel for each request, as in production: the controllers and Factory keep the request and the user they met first
    private function get(string $url, array $arrParams = []) : Crawler
    {
        $this->arrCookies = static::$client->getCookieJar()->all();
        $this->bootKernelWithYouTube();
        return static::$client->request('GET', $url, $arrParams);
    }


    private function bootKernelWithYouTube() : void
    {
        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');

        foreach($this->arrCookies as $cookie) {
            static::$client->getCookieJar()->set($cookie);
        }

        static::getContainer()->set(YouTubeOAuth::class, $this->buildOAuth($this->isConfigured));
        static::getContainer()->set(YouTubeChannelApi::class, $this->buildYouTubeChannelApi());
    }


    private function buildYouTubeChannelApi() : YouTubeChannelApi
    {
        $logger = new class(fn(string $message) => $this->arrLoggedErrors[] = $message) extends AbstractLogger
        {
            public function __construct(private readonly Closure $fxLog) {}

            #[\Override]
            public function log(mixed $level, string|Stringable $message, array $context = []) : void { ($this->fxLog)((string)$message); }
        };

        return new YouTubeChannelApi(
            ['apiKey' => self::API_KEY, 'channelId' => self::CHANNEL_ID], $this->buildHttpClient(),
            new TagAwareAdapter($this->cache), $this->buildProjectDir(),
            new ParameterBag(['kernel.environment' => 'prod']), $this->buildOAuth(), $logger
        );
    }


    private function buildOAuth(bool $isConfigured = true) : YouTubeOAuth
    {
        return new YouTubeOAuth([
            'clientId' => $isConfigured ? 'client-id' : '', 'clientSecret' => $isConfigured ? 'client-secret' : '',
            'channelId' => self::CHANNEL_ID
        ], $this->buildHttpClient(), $this->buildProjectDir());
    }


    private function buildProjectDir() : ProjectDir
    {
        return new ProjectDir( new ContainerBag( new Container( new ParameterBag(['kernel.project_dir' => $this->workDir]) ) ) );
    }


    private function buildHttpClient() : MockHttpClient
    {
        return new MockHttpClient(function(string $httpMethod, string $url, array $arrOptions) : MockResponse {

            $isToken = $url === 'https://oauth2.googleapis.com/token';
            parse_str($isToken ? (string)$arrOptions['body'] : (string)parse_url($url, PHP_URL_QUERY), $arrParams);

            $method = basename((string)parse_url($url, PHP_URL_PATH));
            $bearer = null;
            foreach($arrOptions['normalized_headers']['authorization'] ?? [] as $header) {
                $bearer = str_replace('Authorization: Bearer ', '', $header);
            }

            $this->arrRequests[] = ['method' => $method, 'key' => $arrParams['key'] ?? null, 'bearer' => $bearer, 'params' => $arrParams];

            if( $isToken ) {
                $this->assertSame('POST', $httpMethod);
                return $this->answerAsGoogle($arrParams);
            }

            $this->assertStringStartsWith('https://youtube.googleapis.com/youtube/v3/', $url);
            $this->assertSame('GET', $httpMethod);

            if( $this->youTubeIsDown ) {
                return $this->answer(['error' => ['code' => 403, 'message' => 'quotaExceeded']], 403);
            }

            $isOwner = $bearer === self::ACCESS_TOKEN;

            return match($method) {
                'channels'      => $this->answer(['items' => array_map(fn(string $id) => ['id' => $id], $this->arrChannelIds)]),
                'playlistItems' => $this->answerWithAPage($arrParams, $isOwner),
                'videos'        => $this->videosListIsDown ?
                    $this->answer(['error' => ['code' => 500, 'message' => 'backendError']], 500) : $this->answerWithTheVideos($arrParams, $isOwner),
                default         => static::fail("YouTube is asked for $method")
            };
        });
    }


    private function answer(array $arrData, int $statusCode = 200) : MockResponse
    {
        return new MockResponse(json_encode($arrData, JSON_THROW_ON_ERROR), ['http_code' => $statusCode]);
    }


    private function answerAsGoogle(array $arrParams) : MockResponse
    {
        if( $this->tokenServiceIsDown ) {
            return $this->answer(['error' => 'internal_failure'], 500);
        }

        if( $this->tokenIsRevoked ) {
            return $this->answer(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400);
        }

        $arrToken = ['access_token' => self::ACCESS_TOKEN, 'expires_in' => 3599, 'token_type' => 'Bearer'];

        return match($arrParams['grant_type']) {
            'authorization_code'    => $this->answer($arrToken + ['refresh_token' => self::REFRESH_TOKEN]),
            'refresh_token'         =>
                $arrParams['refresh_token'] === self::REFRESH_TOKEN ? $this->answer($arrToken) : $this->answer(['error' => 'invalid_grant'], 400),
            default                 => static::fail("Google is asked for an unknown grant")
        };
    }


    // the uploads playlist: the owner finds the private videos and the unlisted ones in it, first here, and some twice
    private function answerWithAPage(array $arrParams, bool $isOwner) : MockResponse
    {
        $this->assertSame('UUCalendarVideosTest', $arrParams['playlistId']);

        $fxItem = fn(string $id, string $title, string $privacy, ?string $publishedAt) => [
            'snippet'           => [
                'title' => $title, 'description' => '', 'thumbnails' => ['high' => ['url' => "https://i.ytimg.com/vi/$id/hqdefault.jpg"]]
            ],
            'contentDetails'    => ['videoId' => $id] + ( $publishedAt === null ? [] : ['videoPublishedAt' => $publishedAt] ),
            'status'            => ['privacyStatus' => $privacy]
        ];

        $arrItems = $isOwner ? [
            $fxItem('tliPrivate0', 'Privato', 'private', null),
            $fxItem('tliSchedul0', 'In programma', 'private', null),
            $fxItem('tliUnliste0', 'Non in elenco', 'unlisted', '2026-07-01T12:00:00Z')
        ] : [];

        for($i = 0; $i < self::PUBLIC_VIDEOS; $i++) {

            $publishedAt = new DateTimeImmutable('2026-06-30T12:00:00Z')->modify("-$i days")->format('Y-m-d\TH:i:s\Z');
            $arrItems[] = $fxItem(sprintf('tliPublic%02d', $i), "Video $i & \"altro\"", 'public', $publishedAt);
        }

        // on another page, the public one
        if( $isOwner ) {
            array_splice($arrItems, 2, 0, [$arrItems[1]]);
            $arrItems[] = $arrItems[10];
        }

        $offset     = (int)($arrParams['pageToken'] ?? 0);
        $perPage    = min((int)$arrParams['maxResults'], 50);

        return $this->answer(
            ['kind' => 'youtube#playlistItemListResponse', 'items' => array_slice($arrItems, $offset, $perPage)] +
            ( $offset + $perPage < count($arrItems) ? ['nextPageToken' => (string)($offset + $perPage)] : [] )
        );
    }


    // with the parts asked for only, and the size of the player only with a maxWidth, as YouTube does
    private function answerWithTheVideos(array $arrParams, bool $isOwner) : MockResponse
    {
        $arrIds     = explode(',', $arrParams['id']);
        $arrParts   = explode(',', $arrParams['part']);
        $this->assertLessThanOrEqual(50, count($arrIds), "YouTube refuses more than 50 videos at a time");

        $arrItems = [];
        foreach($arrIds as $id) {

            $isPrivate = in_array($id, ['tliPrivate0', 'tliSchedul0'], true);
            if( $isPrivate && !$isOwner ) {
                continue;
            }

            [$length, $width, $height, $publishedAt] =
                $id === 'tliSchedul0' && $this->scheduledIsAShort ? ['PT29S', '1000', '1778', '2026-07-01T12:00:00Z'] :
                self::PUBLIC_VIDEOS_OF_INTEREST[$id] ?? ['PT10M', '1000', '563', '2026-07-01T12:00:00Z'];

            $arrItems[] = ['id' => $id] + array_intersect_key([
                'snippet'           => [
                    'title'         => match($id) { 'tliPrivate0' => 'Privato', 'tliSchedul0' => 'In programma', default => $id },
                    'publishedAt'   => $publishedAt
                ],
                'status'            =>
                    ['privacyStatus' => $isPrivate ? 'private' : 'public'] +
                    ( $id === 'tliSchedul0' ? ['publishAt' => '2036-12-24T15:30:00Z'] : [] ),
                'contentDetails'    => ['duration' => $length],
                'player'            =>
                    ['embedHtml' => '<iframe></iframe>'] +
                    ( $width === null || empty($arrParams['maxWidth']) ? [] : ['embedWidth' => $width, 'embedHeight' => $height] )
            ], array_flip($arrParts));
        }

        return $this->answer(['items' => $arrItems]);
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 👷 The forged phpBB login ***">
    private function loginWithForgedPhpBBCookies(int $userId, bool $isYouTubeConfigured = true) : void
    {
        $this->bootWithYouTube($isYouTubeConfigured);

        $this->getConnection()->executeStatement(
            "REPLACE INTO " . $this->forumTable('sessions') . "
                (session_id, session_user_id, session_last_visit, session_start, session_time,
                 session_ip, session_browser, session_forwarded_for, session_page, session_autologin)
            VALUES (?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), '127.0.0.1', 'phpunit', '', 'index.php', 1)",
            [$this->fakeSessionId($userId), $userId]
        );

        $this->getConnection()->executeStatement(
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


    // user_type 0: a normal user, no founder (3), who is an administrator whatever the groups
    private function findEditorWhoIsNoAdministrator() : int
    {
        $memberOf = fn(string $groupNames) => "
            SELECT 1 FROM " . $this->forumTable('user_group') . " AS user_group
            INNER JOIN " . $this->forumTable('groups') . " AS `groups` ON `groups`.group_id = user_group.group_id
            WHERE user_group.user_id = users.user_id AND user_group.user_pending = 0 AND `groups`.group_name IN($groupNames)
        ";

        $userId =
            $this->getConnection()->fetchOne("
                SELECT users.user_id FROM " . $this->forumTable('users') . " AS users
                WHERE
                    users.user_type = 0 AND
                    EXISTS(" . $memberOf("'TLI-Staff', 'GLOBAL_MODERATORS'") . ") AND
                    NOT EXISTS(" . $memberOf("'ADMINISTRATORS'") . ")
                ORDER BY users.user_id LIMIT 1
            ");

        if( $userId === false ) {
            $this->markTestSkipped("The forum has no member of the staff who is no administrator");
        }

        return (int)$userId;
    }


    // any 32-char id works: the Symfony-side lookup only joins sessions + sessions_keys by exact value
    private function fakeSessionId(int $userId) : string { return md5(self::class . $userId); }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }


    private function forumTable(string $tableName) : string { return $_ENV["APP_FORUM_DB_NAME"] . ".phpbb_" . $tableName; }


    #[\Override]
    protected function tearDown() : void
    {
        foreach($this->arrForgedUserIds as $userId) {

            $this->getConnection()->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions') . " WHERE session_id = ? AND session_user_id = ?",
                [$this->fakeSessionId($userId), $userId]
            );

            $this->getConnection()->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions_keys') . " WHERE key_id = MD5(?) AND user_id = ?",
                [self::FAKE_PHPBB_RAW_KEY_PREFIX . $userId, $userId]
            );
        }

        new Filesystem()->remove($this->workDir);
        parent::tearDown();
    }
    //</editor-fold>
}
