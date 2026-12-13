<?php
namespace App\Service;

use App\Entity\NewsletterExpiringWarn;
use App\Entity\NewsletterOpener;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Exception\YouTubeException;
use App\Repository\NewsletterExpiringWarnRepository;
use App\Repository\NewsletterOpenerRepository;
use App\Service\Cms\Article;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\Image;
use App\Service\Cms\Tag;
use App\Service\PhpBB\Topic;
use App\ServiceCollection\Cms\ArticleCollection;
use App\ServiceCollection\PhpBB\TopicCollection;
use App\ServiceCollection\UserCollection;
use Exception;
use stdClass;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TurboLabIt\BaseCommand\Service\DateMagician;
use TurboLabIt\BaseCommand\Service\ProjectDir;
use TurboLabIt\Encryptor\Encryptor;
use TurboLabIt\MessengersBundle\TelegramMessenger;
use Twig\Environment;

use function Symfony\Component\Clock\now;


class Newsletter extends Mailer
{
    const array FORBIDDEN_WORDS = ['example.com', 'casino', 'casinò', 'scommesse', 'betting'];
    const string TITLE = "Questa settimana su TLI";
    // the most a playlistItems.list call gives (the same list ShareOnSocial reads): far more than a week's videos
    const int VIDEOS_MAX = 50;

    protected string $newsletterOnSiteUrl;
    protected string $privacyUrl;
    protected string $newsletterName;
    protected string $subject;
    protected array $arrVideos = [];
    protected array $arrShorts = [];
    protected Tag $tagNewsletterTli;
    protected User $userSystem;
    protected array $arrRecipients = [];
    protected int $totalSubscribersCount;
    protected array $arrTopProviders;
    protected bool $showingTestArticles     = false;
    protected bool $showingTestTopics       = false;
    protected bool $addTimestampToWebArticle= false;


    public function __construct(
        #[Autowire(param: 'mailer_config')] array $arrConfig,
        #[Autowire([
            'from'      => ['address' => 'newsletter@turbolab.it'],
            'subject'   => ['useTopArticleTitleAsEmailSubject' => '%env(bool:APP_NEWSLETTER_USE_TOP_ARTICLE_TITLE_AS_EMAIL_SUBJECT)%']
        ])] array $arrExtraConfig,
        protected ArticleCollection $articleCollection, protected YouTubeChannelApi $YouTube,
        protected TopicCollection $topicCollection,
        protected UserCollection $userCollection, protected Factory $factory,
        protected UrlGeneratorInterface $urlGenerator, protected Encryptor $encryptor,
        protected Environment $twig, protected TelegramMessenger $alertMessenger,
        MailerInterface $mailer, ProjectDir $projectDir, #[\Override] protected ParameterBagInterface $parameters,
        protected Image $spotlight, protected ArticleEditor $articleOnTheWebEditor
    )
    {
        // init to homepage (failsafe)
        $this->newsletterOnSiteUrl = $this->privacyUrl =
            $urlGenerator->generate("app_home", [], UrlGeneratorInterface::ABSOLUTE_URL);

        $newsletterDate =
            new DateMagician()->intlFormat(
                now('+1 day'), DateMagician::INTL_FORMAT_IT_DATE_COMPLETE
            );

        $this->newsletterName = static::TITLE . " ($newsletterDate)";

        parent::__construct(
            array_replace_recursive($arrConfig, $arrExtraConfig),
            $this->factory->getForumUrlGenerator(),
            $mailer, $projectDir, $parameters
        );
    }


    public function getRepositoryExpiringWarn() : NewsletterExpiringWarnRepository
    {
        return $this->factory->getEntityManager()->getRepository(NewsletterExpiringWarn::class);
    }

    public function getRepositoryOpener() : NewsletterOpenerRepository
    {
        return $this->factory->getEntityManager()->getRepository(NewsletterOpener::class);
    }


    public function loadContent() : static
    {
        $this->articleCollection->loadLatestForNewsletter();
        $this->loadVideos();
        $this->topicCollection->loadLatestForNewsletter();

        return $this->loadAncillaryContent();
    }


    /**
     * The videos out in the last week, as the articles and the topics (their repositories: from a week ago to now), newest
     * first. The Shorts apart: the e-mail and the web copy list them after the others. When YouTube doesn't answer and no
     * answer of its is stored, the newsletter goes out as in a week without videos rather than not at all; when only the
     * Shorts can't be told apart, they go with the others
     */
    protected function loadVideos() : static
    {
        $this->arrVideos = $this->arrShorts = [];

        try {
            $arrVideos = $this->YouTube->getLatestVideos(static::VIDEOS_MAX);

        } catch(YouTubeException) {
            return $this;
        }

        $since  = now('-1 week');
        $until  = now();
        $arrVideos =
            array_filter($arrVideos, fn(stdClass $video) => $video->publishedAt >= $since && $video->publishedAt <= $until);

        if( empty($arrVideos) ) {
            return $this;
        }

        try {
            $arrShortIds = $this->YouTube->getShortIds( array_column($arrVideos, 'id') );

        } catch(YouTubeException) {
            $arrShortIds = [];
        }

        foreach($arrVideos as $video) {

            if( in_array($video->id, $arrShortIds, true) ) {
                $this->arrShorts[] = $video;

            } else {
                $this->arrVideos[] = $video;
            }
        }

        return $this;
    }


    protected function loadAncillaryContent() : static
    {
        if( empty($this->privacyUrl) ) {

            $this->privacyUrl =
                $this->factory->createArticle()->load(Article::ID_PRIVACY_POLICY)
                    ->getUrl();
        }

        $this->tagNewsletterTli ??= $this->factory->createTag()->load(Tag::ID_NEWSLETTER_TLI);
        $this->userSystem       ??= $this->factory->createUser()->load(User::ID_SYSTEM);

        $this->spotlight->loadSpotlightForNewsletter();

        $this->generateSubject();

        return $this;
    }


    public function generateSubject() : static
    {
        $this->subject = $this->newsletterName;

        if( !$this->arrConfig["subject"]["useTopArticleTitleAsEmailSubject"] ) {
            return $this;
        }

        $firstArticleTitle = $this->articleCollection->first()?->getTitle();

        if( empty($firstArticleTitle) ) {
            return $this;
        }

        $this->subject = '"' . $firstArticleTitle . '" e altre novità | ' . $this->newsletterName;
        return $this;
    }


    public function loadTestArticles() : static
    {
        $this->showingTestArticles = true;
        $this->articleCollection->loadRandom( random_int(2,7) );
        return $this->loadAncillaryContent();
    }


    public function loadTestTopics() : static
    {
        $this->showingTestTopics = true;
        $this->topicCollection->loadRandom( random_int(5,20) );
        return $this;
    }


    public function loadTestRecipients() : static
    {
        // count total subscribers and get top providers
        $this->loadRecipients();

        $this->arrRecipients =
            $this->userCollection
                ->loadNewsletterTestRecipients()
                ->getAll();

        return $this;
    }


    public function loadRecipients() : static
    {
        $this->arrRecipients =
            $this->userCollection
                ->loadNewsletterSubscribers()
                ->getAll();

        $this->totalSubscribersCount    = $this->userCollection->count();
        $this->arrTopProviders          = $this->userCollection->getTopEmailProviders();

        return $this;
    }


    public function countArticles() : int { return $this->articleCollection->count(); }

    public function countTopics() : int { return $this->topicCollection->count(); }

    public function getRecipients() : array { return $this->arrRecipients; }

    public function getSubject() : string { return $this->subject; }

    public function countRecipients() : int { return $this->userCollection->count(); }

    public function countRecipientsOfTheYear() : int
    {
        $yearStart  = now('first day of January this year 00:00:00')->getTimestamp();
        $yearEnd    = now('last day of December this year 23:59:59')->getTimestamp();
        $num        = 0;

        $this->userCollection->iterate(function(User $user) use($yearStart, $yearEnd, &$num) {

            $userReg = $user->getRegistrationDate()->getTimestamp();
            if( $userReg > $yearStart && $userReg < $yearEnd ) {
                $num++;
            }
        });

        return $num;
    }


    public function getTopEmailProviders() : array { return $this->arrTopProviders; }


    public function buildForOne(User $user) : static
    {
        $homeUrl        = $this->urlGenerator->generate('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $unsubscribeUrl = $user->getNewsletterUnsubscribeUrl();

        $arrTemplateParams = [
            "Articles"                      => $this->articleCollection,
            "showingTestArticles"           => $this->showingTestArticles,
            "Videos"                        => $this->arrVideos,
            "Shorts"                        => $this->arrShorts,
            "youTubeChannelUrl"             => YouTubeChannelApi::CHANNEL_URL,
            "Topics"                        => $this->topicCollection,
            "showingTestTopics"             => $this->showingTestTopics,
            "openerUrl"                     => $user->getNewsletterOpenerUrl(),
            "homeWithOpenerUrl"             => $user->getNewsletterOpenerUrl($homeUrl),
            "forumWithOpenerUrl"            => $user->getNewsletterOpenerUrl( $homeUrl . "forum/" ),
            "privacyWithOpenerUrl"          => $user->getNewsletterOpenerUrl($this->privacyUrl),
            "unsubscribeUrl"                => $unsubscribeUrl,
            "newsletterOnSiteWithOpenerUrl" => $user->getNewsletterOpenerUrl($this->newsletterOnSiteUrl),
            "feedbackTopicWithOpenerUrl"    => $user->getNewsletterOpenerUrl(
                $homeUrl . "forum/posting.php?mode=reply&t=" . Topic::ID_NEWSLETTER_COMMENTS
            ),
            "subscriberCount"               => $this->totalSubscribersCount,
            "TopEmailProviders"             => $this->arrTopProviders,
        ];

        return
            $this
                ->addUnsubscribeHeader($unsubscribeUrl, null)
                ->build(
                $this->subject, "newsletter/email.html.twig", $arrTemplateParams,
                [[ "name" => $user->getUsername(), "address" => $user->getEmail() ]]
            );
    }


    public function getPreviewUrl() : string
    {
        return $this->urlGenerator->generate("app_newsletter_preview", [], UrlGeneratorInterface::ABSOLUTE_URL);
    }


    public function sendLowContentNotification() : string
    {
        $message =
            "<b>Newsletter error</b>" . PHP_EOL .
            "Contenuti insufficienti per generare la newsletter";

        $this->alertMessenger->sendErrorMessage($message);

        return $message;
    }


    public function setAddTimestampToWebArticle(bool $addTimestampToWebArticle = true) : static
    {
        $this->addTimestampToWebArticle = $addTimestampToWebArticle;
        return $this;
    }


    public function loadExistingWebArticle() : ArticleEditor
    {
        return $this->articleOnTheWebEditor->loadExistingNewsletterOnTheWeb();
    }


    public function saveOnTheWeb(bool $persist) : ?ArticleEditor
    {
        $articleBody =
            $this->twig->render('newsletter/article.html.twig', [
                    "Spotlight"         => $this->spotlight,
                    "Articles"          => $this->articleCollection,
                    "Topics"            => $this->topicCollection,
                    "Videos"            => $this->arrVideos,
                    "Shorts"            => $this->arrShorts,
                    "youTubeChannelUrl" => YouTubeChannelApi::CHANNEL_URL,
                    "newsletterUrl"     => $this->factory->createArticle()->load(Article::ID_NEWSLETTER)->getUrl(),
                    "subscriberCount"   => $this->totalSubscribersCount,
                    "TopEmailProviders" => $this->arrTopProviders,
                ]
            );

        $topicComment = $this->factory->createTopic()->load(Topic::ID_NEWSLETTER_COMMENTS);

        $articleTitle = $this->newsletterName;
        if( $this->addTimestampToWebArticle ) {
            $articleTitle .= ' - ' . now()->format('H:i:s');
        }

        $article =
            $this->articleOnTheWebEditor
                ->setTitle($articleTitle)
                ->addAuthor($this->userSystem)
                ->addTag($this->tagNewsletterTli, $this->userSystem)
                ->setFormat(ArticleFormat::ARTICLE)
                ->setBody($articleBody)
                ->setPublishedAt(
                    now()
                        ->modify('+1 day')
                        ->setTime(0, 0)
                )
                ->setCommentsTopic($topicComment)
                ->setPublishingStatus(PublishingStatus::PUBLISHED)
                ->excludeFromPeriodicUpdateList()
                ->save($persist);

        if($persist) {
            $this->newsletterOnSiteUrl = $article->getUrl();
        }

        return $this->articleOnTheWebEditor;
    }


    public function confirmOpener(int $userId) : bool
    {
        try {
            $userEntity = $this->factory->createUser()->load($userId)->getEntity();

            $opener = $this->getRepositoryOpener()->getByUserOrNew($userEntity);
            $opener->setUpdatedAt( now() );

            $this->getRepositoryExpiringWarn()->deleteByUserId($userId);

            $this->factory->getEntityManager()->persist($opener);
            $this->factory->getEntityManager()->flush();

        } catch (Exception) { return false; }

        return true;
    }


    public function unsubscribeUser(User $user) : static
    {
        $user->unsubscribeFromNewsletter();

        $userId = $user->getId();
        $this->getRepositoryOpener()->deleteByUserId($userId);
        $this->getRepositoryExpiringWarn()->deleteByUserId($userId);

        $this->factory->getEntityManager()->flush();

        return $this;
    }
}
