<?php
namespace App\Command;

use App\Enum\ImageSize;
use App\Service\Cms\Article;
use App\Service\HtmlProcessorBase;
use App\Service\IndexNow;
use App\Service\YouTubeChannelApi;
use App\ServiceCollection\Cms\ArticleCollection;
use DateInterval;
use DateTimeImmutable;
use Exception;
use stdClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Filesystem;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;
use Doctrine\ORM\EntityManagerInterface;
use TurboLabIt\MessengersBundle\BaseMessenger;
use TurboLabIt\MessengersBundle\FacebookPageMessenger;
use TurboLabIt\MessengersBundle\LinkedInPageMessenger;
use TurboLabIt\MessengersBundle\TelegramMessenger;
use TurboLabIt\MessengersBundle\TwitterMessenger;

use function Symfony\Component\Clock\now;

/**
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md
 */
#[AsCommand(
    name: 'ShareOnSocial',
    description: 'Share articles and YouTube videos on social media',
    aliases: ['social']
)]
class ShareOnSocialCommand extends AbstractBaseCommand
{
    const int QUIET_HOURS_END       =  8;
    // the window of a run with no record, of the articles or of the videos (a new server, or a lost file: a deploy
    // keeps it). Keep it synced with the cron
    // https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/prod/cron
    const int EXEC_INTERVAL         = 15;
    // how far back a run reaches for the articles, whatever the record says (a cron down for a day, an old file
    // restored): the channels get no stale articles, and a stale record re-shares half a day at most. The longest wait
    // between two runs is the night, from the 23:45 run to the 08:00 one: 8h15m, 9h15m when the clock goes back in
    // October. 12 hours cover that, and the last 11 runs of the evening failing too
    const int ARTICLES_MAX_HOURS_AGO = 12;
    const string CLI_OPT_SERVICES   = 'service';
    const string STATE_ARTICLES_SHARED_UNTIL    = 'articlesSharedUntil';
    const string STATE_VIDEOS_SHARED_UNTIL      = 'videosSharedUntil';
    // the YouTube Shorts that go on our Facebook page as Reels too, the file itself, out at the same time: their link
    // isn't shared there, or they would be on the page twice. A trial, until the end of February 2027
    // https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md
    const array VIDEOS_ON_FACEBOOK_AS_REELS     = [
        '1gyLUMIHdt4', 'N0Jgnk3ALCU', '5uJLCGAah4w', 'Q8UopcG3AJA', 'PJxg2NmmSN0', 'lXVvnyKcJRw'
    ];
    // a trial, as long as these dates say: on Facebook, every other article (the even IDs) goes out as a photo with a
    // text, the others as a link, as always. The photos reach many more people there, the links hardly anybody
    // https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md
    const string FACEBOOK_PHOTOS_FROM           = '2027-01-07';
    const string FACEBOOK_PHOTOS_UNTIL          = '2027-02-04';

    #[\Override]
    protected bool $allowDryRunOpt  = true;
    #[\Override]
    protected bool $allowIdOpt      = true;

    protected DateTimeImmutable $oNow;
    protected array $arrYouTubeVideos = [];
    protected array $arrServiceFilter = [];
    // the newest article handled: its publication time, and its ID, which tells apart the articles out at the same
    // time. Null on a run that doesn't follow the record (an article given with --id)
    protected ?DateTimeImmutable $articlesSharedUntil = null;
    protected int $articlesSharedUntilId = 0;
    protected DateTimeImmutable $videosSharedUntil;


    public function __construct(
        protected EntityManagerInterface $em, #[\Override] protected ParameterBagInterface $parameters,
        protected ArticleCollection $articleCollection, protected YouTubeChannelApi $YouTubeChannel,
        protected TelegramMessenger $telegram, protected FacebookPageMessenger $facebook,
        protected TwitterMessenger $twitter, protected LinkedInPageMessenger $linkedIn, protected IndexNow $indexNow,
        // in var/, which a deploy keeps: the cache, the YouTube list included, is emptied at each one
        #[Autowire('%kernel.project_dir%/var/share-on-social.json')] protected string $stateFilePath
    )
    {
        parent::__construct();
        $this->oNow = now();
    }


    public function __invoke(
        #[Option('Limit to these services', self::CLI_OPT_SERVICES)] array $arrServices = []
    ) : int
    {
        $this->arrServiceFilter = $arrServices;
        $isQuietHours   = $this->isQuietHours();
        $cliArticleId   = $this->getCliId();

        if( $isQuietHours && !empty($cliArticleId) ) {

            $this->fxWarning("The execution should stop due to quiet hours. Ignoring due to ID ##$cliArticleId## provided via CLI");

        } elseif( $isQuietHours && $this->isProd() ) {

            $this->fxWarning("Stopping the execution due to quiet hours");
            return $this->endWithSuccess();

        } elseif($isQuietHours) {

            $this->fxWarning("The execution should stop due to quiet hours. Ignoring in non-prod...");
        }


        if( empty($cliArticleId) ) {

            $this
                ->loadArticles()
                ->loadVideos();

        } else {

            $this->fxWarning("Loading ##$cliArticleId## provided via CLI");
            $this->articleCollection->load($cliArticleId);

            if( $this->articleCollection->count() === 0 ) {
                $this->endWithError("Article ##$cliArticleId## not found!");
            }
        }


        if( $this->articleCollection->count() === 0 && count($this->arrYouTubeVideos) === 0) {

            $this->fxWarning("There are neither articles nor videos to share");

            if( $this->isProd() ) {
                return $this->endWithSuccess();
            }

            $this->fxWarning(
                "The execution should stop due to no-articles and no-videos. " .
                "Ignoring in non-prod. Loading some random articles and videos..."
            );

            $this->articleCollection
                ->loadRandom(2);
                //->addIdComplete(Article::ID_QUALITY_TEST);

            $arrVideos = $this->YouTubeChannel->getLatestVideos(50);
            $randomKey = array_rand($arrVideos);
            $this->arrYouTubeVideos = [ $arrVideos[$randomKey] ];
        }

        $arrIndexNowUrls = [];
        foreach($this->articleCollection as $article) {

            // recorded before sharing, as the videos: a run that dies halfway must not share it again on the next one
            $this->recordArticleShared($article);

            // a newsletter's page says noindex: nothing to tell the search engines
            if( !$article->isNewsletter() ) {
                $arrIndexNowUrls[] = $article->getUrl();
            }

            $this->shareOnAll([
                "title"     => $article->getTitle(),
                "url"       => $article->getUrl(),
                "prodUrl"   => $this->buildProductionUrl( $article->getUrl() ),
                "spotlight" => $this->buildProductionUrl( $article->getSpotlightOrDefaultMetaUrl(ImageSize::MAX) ),
                "emoji"     => "📰",
                "cta"       => "LEGGI TUTTO",
                "facebookPhoto" => $this->buildFacebookPhoto($article)
            ], $arrServices);
        }

        $this->submitToIndexNow($arrIndexNowUrls, $arrServices);

        foreach($this->arrYouTubeVideos as $video) {

            // recorded before sharing: a run that dies halfway must not share it again on the next one
            $this->recordVideoShared($video->publishedAt);

            $this->shareOnAll([
                "title"     => $video->title,
                "url"       => $video->url,
                "prodUrl"   => $video->url,
                // LinkedIn shows it full width: maxres (1280x720), or high, a 480x360 with black bands above and below
                "spotlight" => $video->largeThumbnailUrl,
                "emoji"     => "📺",
                "cta"       => "GUARDA IL VIDEO",
                "isFacebookReel" => in_array($video->id, static::VIDEOS_ON_FACEBOOK_AS_REELS, true)
            ], $arrServices);
        }

        return $this->endWithSuccess();
    }


    protected function isQuietHours() : bool
    {
        $this->fxTitle("Checking QuietHours...");
        $this->io->text("🛏 Quiet hours: from 00:00 to 0" . static::QUIET_HOURS_END . ":00");
        $this->io->text("🕰 Now it's " . $this->oNow->format("H:i"));

        $currentHour = $this->oNow->format('G');
        if( $currentHour < static::QUIET_HOURS_END ) {

            $this->fxWarning("🌙 YES, it is quiet hours");
            return true;
        }

        $this->fxOK("🌞 NO, it is NOT quiet hours");
        return false;
    }


    /**
     * A window of time before the run lost the articles of a failed run and those out after the 23:45 one, and on the
     * two mornings the clock changes it was an hour off: the run shares every article out after the newest one it has
     * already shared, ARTICLES_MAX_HOURS_AGO back at most
     */
    protected function loadArticles() : static
    {
        $this->fxTitle('Loading articles....');
        $this->loadArticlesSharedUntil();

        // on the timeline, not on the clock's face: on the morning the clock goes back, 12 hours on its face are 13
        $oldest = $this->oNow->sub( new DateInterval('PT' . static::ARTICLES_MAX_HOURS_AGO . 'H') );

        if( $this->articlesSharedUntil < $oldest ) {

            $this->fxWarning(
                "The newest article shared is older than " . static::ARTICLES_MAX_HOURS_AGO . " hours: " .
                "the articles published before " . $oldest->format('Y-m-d H:i:s') . " won't be shared"
            );

            $this->articlesSharedUntil      = $oldest;
            $this->articlesSharedUntilId    = 0;
        }

        $this->fxInfo(
            "Loading the articles published after " . $this->articlesSharedUntil->format('Y-m-d H:i:s') .
            " (after ID ##" . $this->articlesSharedUntilId . "## at that time) up to now..."
        );

        $this->articleCollection->loadLatestForSocialSharing($this->articlesSharedUntil, $this->articlesSharedUntilId, $this->oNow);

        return $this->fxOK("##" . $this->articleCollection->count() . "## article(s) loaded");
    }


    protected function loadArticlesSharedUntil() : static
    {
        $arrRecord      = $this->readState()[static::STATE_ARTICLES_SHARED_UNTIL] ?? null;
        $txtSharedUntil = is_array($arrRecord) ? ($arrRecord['publishedAt'] ?? null) : null;
        $sharedUntilId  = is_array($arrRecord) ? ($arrRecord['id'] ?? null) : null;
        $sharedUntil    = is_string($txtSharedUntil) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $txtSharedUntil) : false;

        // a date to come can only be a mistake (a clock, a test): it would hold back every article until then
        if( $sharedUntil !== false && is_int($sharedUntilId) && $sharedUntil <= $this->oNow ) {

            $this->articlesSharedUntil      = $sharedUntil;
            $this->articlesSharedUntilId    = $sharedUntilId;
            return $this;
        }

        // no record yet (the first run, or the file is gone): the window the runs before this one took, so that what they
        // have already shared doesn't go out again
        $this->fxWarning("No record of the articles already shared in ##" . $this->stateFilePath . "##");
        return $this->saveArticlesSharedUntil($this->getWindowStart(), 0);
    }


    protected function recordArticleShared(Article $article) : static
    {
        $publishedAt = $article->getPublishedAt();

        // only an article that the run's query could return moves the record: never one given with --id (no record), nor
        // the random ones of a run with nothing new (off production), old or still to come
        if(
            empty($this->articlesSharedUntil) || empty($publishedAt) || $publishedAt > $this->oNow ||
            $publishedAt < $this->articlesSharedUntil ||
            ( $publishedAt == $this->articlesSharedUntil && $article->getId() <= $this->articlesSharedUntilId )
        ) {
            return $this;
        }

        return $this->saveArticlesSharedUntil($publishedAt, $article->getId());
    }


    protected function saveArticlesSharedUntil(DateTimeImmutable $sharedUntil, int $sharedUntilId) : static
    {
        $this->articlesSharedUntil      = $sharedUntil;
        $this->articlesSharedUntilId    = $sharedUntilId;

        return
            $this->saveState(static::STATE_ARTICLES_SHARED_UNTIL, [
                'publishedAt'   => $sharedUntil->format(DATE_ATOM),
                'id'            => $sharedUntilId
            ]);
    }


    /**
     * Where the window of a run started, before the records: at the run's minute less EXEC_INTERVAL, at midnight for
     * the first run of the day. Midnight is taken as such, not as minutes back from the run: on the two mornings the
     * clock changes, the 8 hours on its face are 7 or 9
     */
    protected function getWindowStart() : DateTimeImmutable
    {
        $currentHour    = (int)$this->oNow->format('G');
        $currentMin     = (int)$this->oNow->format('i');

        // on the very first execution after quiet hours => select all since the start of quiet hours
        if( $currentHour === static::QUIET_HOURS_END && $currentMin < static::EXEC_INTERVAL ) {

            $this->fxInfo("🌅 This is the very first execution of the day");
            $windowStart = $this->oNow->modify('today midnight');

        } else {

            $this->fxInfo("This is a regular intra-day execution");
            $windowStart =
                $this->oNow
                    ->setTime($currentHour, $currentMin)
                    ->sub( new DateInterval('PT' . static::EXEC_INTERVAL . 'M') );
        }

        $this->fxInfo("⏱ Window start: " . $windowStart->format('Y-m-d H:i:s'));

        return $windowStart;
    }


    /**
     * The list is the one in the cache, shared with the homepage: up to YouTubeChannelApi::CACHE_MINUTES old, longer at
     * night or when the API fails. A window of time before the run would leave out a video the list didn't have yet,
     * once a later list has it: the run shares every video published after the newest one it has already shared
     */
    protected function loadVideos() : static
    {
        $this->fxTitle('Loading videos from YouTube....');
        $this->videosSharedUntil = $this->loadVideosSharedUntil();

        try {
            $arrVideos = $this->YouTubeChannel->getLatestVideos();

        } catch(Exception $ex) {

            // the articles go out anyway: these videos stay newer than the record, the next run shares them
            $this->fxWarning("YouTube didn't answer: " . $ex->getMessage());
            return $this;
        }

        $this->fxInfo("Filtering out the videos published up to " . $this->videosSharedUntil->format('Y-m-d H:i:s') . "...");
        $arrVideos = array_filter($arrVideos, fn(stdClass $video) => $video->publishedAt > $this->videosSharedUntil);
        usort($arrVideos, fn(stdClass $video1, stdClass $video2) => $video1->publishedAt <=> $video2->publishedAt);

        $this->arrYouTubeVideos = $arrVideos;

        return $this->fxOK("##" . count($arrVideos) . "## new videos(s) detected");
    }


    protected function loadVideosSharedUntil() : DateTimeImmutable
    {
        $txtSharedUntil = $this->readState()[static::STATE_VIDEOS_SHARED_UNTIL] ?? null;
        $sharedUntil    = is_string($txtSharedUntil) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $txtSharedUntil) : false;

        // a date to come can only be a mistake (a clock, a test): it would hold back every video until then
        if( $sharedUntil !== false && $sharedUntil <= $this->oNow ) {
            return $sharedUntil;
        }

        // no record yet (the first run, or the file is gone): the window the runs before this one took
        $this->fxWarning("No record of the videos already shared in ##" . $this->stateFilePath . "##");
        $sharedUntil = $this->getWindowStart();
        $this->saveVideosSharedUntil($sharedUntil);

        return $sharedUntil;
    }


    protected function recordVideoShared(DateTimeImmutable $publishedAt) : static
    {
        // the random video of a run with nothing new (off production) is an old one: the record never goes back
        if( $publishedAt <= $this->videosSharedUntil ) {
            return $this;
        }

        $this->videosSharedUntil = $publishedAt;
        return $this->saveVideosSharedUntil($publishedAt);
    }


    protected function saveVideosSharedUntil(DateTimeImmutable $sharedUntil) : static
    {
        return $this->saveState(static::STATE_VIDEOS_SHARED_UNTIL, $sharedUntil->format(DATE_ATOM));
    }


    protected function saveState(string $key, string|array $value) : static
    {
        // a run limited to some services leaves its articles and videos to the next one, which shares them on all
        if( $this->isDryRun(true) || !empty($this->arrServiceFilter) ) {
            return $this;
        }

        $arrState = $this->readState();
        $arrState[$key] = $value;

        // it throws when the file can't be written: a run that can't record an article or a video must not share it, or
        // the next runs would share it again. Written aside and renamed, so a crash never leaves half a file
        new Filesystem()->dumpFile($this->stateFilePath, json_encode($arrState, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $this;
    }


    protected function readState() : array
    {
        if( !is_readable($this->stateFilePath) ) {
            return [];
        }

        $arrState = json_decode((string)file_get_contents($this->stateFilePath), true);
        return is_array($arrState) ? $arrState : [];
    }


    protected function shareOnAll(array $arrParams, array $arrServiceFilter) : static
    {
        $title  = HtmlProcessorBase::decode($arrParams["title"]);
        $url    = $arrParams["url"];
        $emoji  = $arrParams["emoji"];

        $this->fxTitle("$emoji $title");
        $this->io->writeLn("🔗 $url");

        $arrServiceFilter = array_map(strtolower(...), $arrServiceFilter);

        if( !empty($arrServiceFilter) && in_array(BaseMessenger::SERVICE_X, $arrServiceFilter) ) {
            $arrServiceFilter[] = BaseMessenger::SERVICE_TWITTER;
        }

        $arrServicesMap = [
            TelegramMessenger::SERVICE_NAME     => 'shareOnTelegram',
            FacebookPageMessenger::SERVICE_NAME => 'shareOnFacebook',
            TwitterMessenger::SERVICE_NAME      => 'shareOnTwitter',
            LinkedInPageMessenger::SERVICE_NAME => 'shareOnLinkedIn'
        ];

        foreach($arrServicesMap as $serviceName => $fx) {

            if( empty($arrServiceFilter) || in_array($serviceName, $arrServiceFilter) ) {

                $this->$fx($arrParams);
                continue;
            }

            $this->fxWarning(
                'Sharing on ' . ucfirst($serviceName) . ' ' .
                'skipped due to --' . static::CLI_OPT_SERVICES
            );
        }

        return $this;
    }


    protected function buildProductionUrl(string $url) : string
    {
        $parts  = parse_url($url);
        $host   = $parts['host'];
        $arrHostParts = explode('.', $host);

        if( count($arrHostParts) > 2 ) {

            $arrNewHostParts    = array_slice($arrHostParts, -2);
            $newHost            = implode('.', $arrNewHostParts);
            $prodUrl            = str_replace("https://$host", "https://$newHost", $url);

        } else {

            $prodUrl = $url;
        }

        return $prodUrl;
    }


    protected function shareOnTelegram(array $arrParams) : static
    {
        $this->io->write("✴ Telegram: ");

        $title          = $arrParams["title"];
        $url            = $arrParams["prodUrl"];
        $emoji          = $arrParams["emoji"];
        $buttonLabel    = $arrParams["cta"];

        try {
            $messageHtml = $this->buildTelegramArticleMessageHtml($emoji, $url, $title);

            $this->telegram
                ->setMessageButtons([[
                    "text"  => "👉🏻 $buttonLabel 👈🏻",
                    "url"   => $url
                ]]);

            if( $this->isNotDryRun() ) {

                $result = $this->telegram->sendMessageToChannel($messageHtml);
                $url = $this->telegram->buildNewMessageUrl($result);
                $this->io->writeln("<info>$url</info>");
            }

        } catch(Exception $ex) {

            $this->io->writeln("<error>ERROR: " . $ex->getMessage()  . "</error>");
            $this->sendAlert("Telegram", $ex, $title, $url);
        }

        return $this;
    }


    /**
     * Compose the Telegram channel message (parse_mode=HTML). The dynamic parts (article/video
     * title and URL) are HTML-escaped so a crafted title cannot break out of the anchor and inject
     * its own markup into the official channel post — phishing under our brand, or a broken message
     * that the Telegram API rejects (security-audit #29). htmlspecialchars() emits exactly < > & "
     * as &lt; &gt; &amp; &quot;, which are the four entities TelegramMessenger::messageEncoder()
     * preserves, so the escaping survives to Telegram as literal text instead of being decoded back
     * into live markup. The structural <b>/<a> tags stay intact because they are not user input.
     */
    protected function buildTelegramArticleMessageHtml(string $emoji, string $url, string $title) : string
    {
        $safeUrl    = htmlspecialchars($url, ENT_QUOTES);
        $safeTitle  = htmlspecialchars($title, ENT_QUOTES);
        return "<b>$emoji <a href=\"$safeUrl\">$safeTitle</a></b>";
    }


    protected function shareOnFacebook(array $arrParams) : static
    {
        $this->io->write("✴ Facebook: ");

        if( !empty($arrParams["isFacebookReel"]) ) {

            $this->io->writeln("<info>skipped, the page has this video as a Reel</info>");
            return $this;
        }

        $title  = $arrParams["title"];
        // Facebook could ban the app (???) for posting unreachable URLs => forcing production URLs, even on dev/staging
        $url    = $arrParams["prodUrl"];

        try {
            if( $this->isNotDryRun() ) {

                $arrPhoto = $arrParams["facebookPhoto"] ?? null;

                $postId =
                    empty($arrPhoto)
                        ? $this->facebook->sendUrl($url)
                        : $this->facebook->sendImage($arrPhoto["image"], $arrPhoto["text"]);

                $url = $this->facebook->buildMessageUrl($postId);
                $this->io->writeln("<info>$url</info>");
            }

        } catch(Exception $ex) {

            $this->io->writeln("<error>ERROR: " . $ex->getMessage()  . "</error>");
            $this->sendAlert("Facebook", $ex, $title, $url);
        }

        return $this;
    }


    /**
     * The photo post of an article on Facebook, or null when the article goes there as a link: the spotlight, and its
     * title, link and abstract. The link right below the title: Facebook folds a long text after its first lines
     */
    protected function buildFacebookPhoto(Article $article) : ?array
    {
        if(
            $article->getId() % 2 !== 0 ||
            $this->oNow < new DateTimeImmutable(static::FACEBOOK_PHOTOS_FROM) ||
            $this->oNow >= new DateTimeImmutable(static::FACEBOOK_PHOTOS_UNTIL)
        ) {
            return null;
        }

        $text =
            HtmlProcessorBase::decode( $article->getTitle() ) . PHP_EOL .
            $this->buildProductionUrl( $article->getShortUrl() ) . PHP_EOL . PHP_EOL .
            $article->getAbstract();

        return [
            // not the largest size: it often is a PNG over 1 MB, which Facebook may show pixelated, and it refuses 4 MB
            "image" => $this->buildProductionUrl( $article->getSpotlightOrDefaultMetaUrl(ImageSize::REG) ),
            "text"  => trim($text)
        ];
    }


    protected function shareOnTwitter(array $arrParams) : static
    {
        $this->io->write("✴ Twitter: ");

        $emoji  = $arrParams["emoji"];
        $title  = $arrParams["title"];
        $url    = $arrParams["prodUrl"];

        try {
            $message = "$emoji $title $url";

            if( $this->isNotDryRun() ) {

                $postId = $this->twitter->sendMessage($message);
                $url    = $this->twitter->buildMessageUrl($postId);
                $this->io->writeln("<info>$url</info>");
            }

        } catch(Exception $ex) {

            $this->io->writeln("<error>ERROR: " . $ex->getMessage()  . "</error>");
            $this->sendAlert("Twitter", $ex, $title, $url);
        }

        return $this;
    }


    protected function shareOnLinkedIn(array $arrParams) : static
    {
        $this->io->write("✴ LinkedIn: ");

        $title          = $arrParams["title"];
        $url            = $arrParams["prodUrl"];
        $spotlight      = $arrParams["spotlight"];

        try {
            if( $this->isNotDryRun() ) {

                // an image post: LinkedIn shows a post with a link as a small card (docs/social-network-sharing.md)
                $result = $this->linkedIn->sendUrlWithAttachedImage($title, $url, $spotlight);
                $url    = $this->linkedIn->buildNewMessageUrl($result);
                $this->io->writeln("<info>$url</info>");
            }

        } catch(Exception $ex) {

            $this->io->writeln("<error>ERROR: " . $ex->getMessage()  . "</error>");
            $this->sendAlert("LinkedIn", $ex, $title, $url);
        }

        return $this;
    }


    /**
     * The articles of the run go to IndexNow (App\Service\IndexNow) in one request, after the social networks: the
     * search engines that take part, Bing first (DuckDuckGo, Yahoo, Ecosia, Copilot's and ChatGPT's searches use its
     * index), hear of them at once instead of when their crawler comes back. Production only: elsewhere they're the
     * addresses of a site the engines can't reach, with a key they can't read. Not the videos (YouTube's addresses), nor
     * the newsletters (noindex)
     */
    protected function submitToIndexNow(array $arrUrls, array $arrServiceFilter) : static
    {
        if( empty($arrUrls) ) {
            return $this;
        }

        $this->fxTitle("🔎 IndexNow");
        foreach($arrUrls as $url) {
            $this->io->writeln("🔗 $url");
        }

        $arrServiceFilter = array_map(strtolower(...), $arrServiceFilter);
        if( !empty($arrServiceFilter) && !in_array(IndexNow::SERVICE_NAME, $arrServiceFilter) ) {
            return $this->fxWarning('IndexNow skipped due to --' . static::CLI_OPT_SERVICES);
        }

        if( !$this->isProd() ) {
            return $this->fxWarning("IndexNow skipped: production only, the search engines can't reach these addresses");
        }

        if( !$this->isNotDryRun() ) {
            return $this->fxWarning("IndexNow skipped due to --dry-run");
        }

        try {
            $status = $this->indexNow->submit($arrUrls);
            $this->fxOK("IndexNow: $status, " . count($arrUrls) . " address(es) submitted");

        } catch(Exception $ex) {

            $this->io->writeln("<error>ERROR: " . $ex->getMessage()  . "</error>");
            $this->sendAlert("IndexNow", $ex, count($arrUrls) . " article(s)", implode(' ', $arrUrls));
        }

        return $this;
    }


    protected function sendAlert(string $serviceName, Exception $ex, string $title, string $url) : static
    {
        // escape the dynamic parts: the exception message can echo attacker-controlled input and
        // the whole thing is sent to Telegram with parse_mode=HTML (same class of bug as #29).
        $message =
            "<b>ShareOnSocial error on $serviceName</b>" . PHP_EOL .
            "<code>" . htmlspecialchars($ex->getMessage(), ENT_QUOTES) . "</code>" . PHP_EOL .
            "URL: " . htmlspecialchars($url, ENT_QUOTES);

        if( $this->isDevOrTest() ) {

            $this
                ->fxWarning("The following error would be delivered via Telegram, but it's disabled in this environment")
                ->fxWarning($message);

        } else {

            $this->telegram
                ->setMessageButtons([])
                ->sendErrorMessage($message);
        }

        return $this;
    }
}
