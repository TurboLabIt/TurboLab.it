<?php
namespace App\Command;

use App\Enum\ImageSize;
use App\Service\HtmlProcessorBase;
use App\Service\YouTubeChannelApi;
use App\ServiceCollection\Cms\ArticleCollection;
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
    // the articles' window (and the videos', on a run with no record of them yet): keep it synced with the cron
    // https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/prod/cron
    const int EXEC_INTERVAL         = 15;
    const string CLI_OPT_SERVICES   = 'service';
    const string STATE_VIDEOS_SHARED_UNTIL = 'videosSharedUntil';

    #[\Override]
    protected bool $allowDryRunOpt  = true;
    #[\Override]
    protected bool $allowIdOpt      = true;

    protected DateTimeImmutable $oNow;
    protected array $arrYouTubeVideos = [];
    protected array $arrServiceFilter = [];
    protected DateTimeImmutable $videosSharedUntil;


    public function __construct(
        protected EntityManagerInterface $em, #[\Override] protected ParameterBagInterface $parameters,
        protected ArticleCollection $articleCollection, protected YouTubeChannelApi $YouTubeChannel,
        protected TelegramMessenger $telegram, protected FacebookPageMessenger $facebook,
        protected TwitterMessenger $twitter, protected LinkedInPageMessenger $linkedIn,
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

        foreach($this->articleCollection as $article) {
            $this->shareOnAll([
                "title"     => $article->getTitle(),
                "url"       => $article->getUrl(),
                "prodUrl"   => $this->buildProductionUrl( $article->getUrl() ),
                "spotlight" => $this->buildProductionUrl( $article->getSpotlightOrDefaultMetaUrl(ImageSize::MAX) ),
                "emoji"     => "📰",
                "cta"       => "LEGGI TUTTO"
            ], $arrServices);
        }

        foreach($this->arrYouTubeVideos as $video) {

            // recorded before sharing: a run that dies halfway must not share it again on the next one
            $this->recordVideoShared($video->publishedAt);

            $this->shareOnAll([
                "title"     => $video->title,
                "url"       => $video->url,
                "prodUrl"   => $video->url,
                "spotlight" => $video->thumbnails->high->url,
                "emoji"     => "📺",
                "cta"       => "GUARDA IL VIDEO"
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


    protected function loadArticles() : static
    {
        $this->fxTitle('Loading articles....');

        $maxMinutes = $this->getMaxEligibleMinutesAgo();

        $this->fxInfo("Loading articles published in the last $maxMinutes minutes...");
        $this->articleCollection->loadLatestForSocialSharing($maxMinutes);

        return $this->fxOK("##" . $this->articleCollection->count() . "## article(s) loaded");
    }


    protected function getMaxEligibleMinutesAgo() : int
    {
        // on the very first execution after quiet hours => select all since the start of quiet hours
        $currentHour    = $this->oNow->format('G');
        $currentMin     = $this->oNow->format('i');

        if( $currentHour == static::QUIET_HOURS_END && $currentMin < static::EXEC_INTERVAL ) {

            $this->fxInfo("🌅 This is the very first execution of the day");

            $oLastMidnight  = now('midnight');
            $maxMinutes = ( $this->oNow->format('U') - $oLastMidnight->format('U') ) / 60;
            $maxMinutes = ceil($maxMinutes);

        } else {

            $this->fxInfo("This is a regular intra-day execution");
            $maxMinutes = static::EXEC_INTERVAL;
        }

        $maxEligibleTime = now("-$maxMinutes minutes")->format('Y-m-d H:i:s');
        $this->fxInfo("⏱ Max eligible: $maxMinutes minutes ago ($maxEligibleTime)");

        return $maxMinutes;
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
        $maxMinutes     = $this->getMaxEligibleMinutesAgo();
        $sharedUntil    = $this->oNow->modify("-$maxMinutes minutes");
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
        // a run limited to some services leaves the videos to the next one, which shares them on all
        if( $this->isDryRun(true) || !empty($this->arrServiceFilter) ) {
            return $this;
        }

        $arrState = $this->readState();
        $arrState[static::STATE_VIDEOS_SHARED_UNTIL] = $sharedUntil->format(DATE_ATOM);

        // it throws when the file can't be written: a run that can't record a video must not share it, or the next
        // runs would share it again. Written aside and renamed, so a crash never leaves half a file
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

        $title  = $arrParams["title"];
        // Facebook could ban the app (???) for posting unreachable URLs => forcing production URLs, even on dev/staging
        $url    = $arrParams["prodUrl"];

        try {
            if( $this->isNotDryRun() ) {

                $postId = $this->facebook->sendUrl($url);
                $url = $this->facebook->buildMessageUrl($postId);
                $this->io->writeln("<info>$url</info>");
            }

        } catch(Exception $ex) {

            $this->io->writeln("<error>ERROR: " . $ex->getMessage()  . "</error>");
            $this->sendAlert("Facebook", $ex, $title, $url);
        }

        return $this;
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

                $result = $this->linkedIn->sendUrl($title, $url, $spotlight);
                $url    = $this->linkedIn->buildNewMessageUrl($result);
                $this->io->writeln("<info>$url</info>");
            }

        } catch(Exception $ex) {

            $this->io->writeln("<error>ERROR: " . $ex->getMessage()  . "</error>");
            $this->sendAlert("LinkedIn", $ex, $title, $url);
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
