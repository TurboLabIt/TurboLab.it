<?php
namespace App\Command;

use App\Enum\ArticleFormat;
use App\Enum\ImageSize;
use App\Enum\PublishingStatus;
use App\Repository\PhpBB\PostRepository;
use App\Repository\PhpBB\TopicRepository;
use App\Repository\PhpBB\UserRepository;
use App\Service\Cms\Article;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\ArticlePlanner;
use App\Service\Cms\Image;
use App\Service\Cms\Tag;
use App\Service\Factory;
use App\Service\Newsletter;
use App\Service\User;
use App\ServiceCollection\Cms\ArticleCollection;
use App\ServiceCollection\UserCollection;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;
use Twig\Environment;

use function Symfony\Component\Clock\now;


#[AsCommand(name: 'ChristmasArticleGenerator', description: 'Create or update the Christmas article with this year\'s stats')]
class ChristmasArticleGeneratorCommand extends AbstractBaseCommand
{
    const string ARTICLE_TITLE = "Auguri di buone feste da TLI";

    #[\Override]
    protected bool $allowDryRunOpt = true;

    protected ArticleCollection $articlesNew;
    protected ArticleCollection $newsNew;
    protected ArticleCollection $articlesTli;
    protected ArticleCollection $articlesWindows;
    protected ArticleCollection $articlesLinux;
    protected ArticleCollection $articlesAndroid;
    protected ArticleCollection $articlesHardware;

    protected UserCollection $usersNew;
    protected UserCollection $usersTopPosters;
    protected UserCollection $authors;

    protected Article $articleNewsletter;
    protected Article $articleJoinTli;

    // each list's tag, linked below the list in the article, as $tagTli is
    protected Tag $tagWindows;
    protected Tag $tagLinux;
    protected Tag $tagAndroid;
    protected Tag $tagHardware;


    public function __construct(
        protected Factory $factory,
        protected PostRepository $forumPostRepository, protected TopicRepository $forumTopicRepository,
        protected UserRepository $userRepository,
        protected Environment $twig, protected User $articleAuthor, protected Tag $tagTli,
        protected Image $spotlight, protected ArticleEditor $articleEditor,
        protected Newsletter $newsletter, protected ArticlePlanner $articlePlanner
    )
    {
        $this->articlesNew      = $factory->createArticleCollection();
        $this->newsNew          = $factory->createArticleCollection();
        $this->articlesTli      = $factory->createArticleCollection();
        $this->articlesWindows  = $factory->createArticleCollection();
        $this->articlesLinux    = $factory->createArticleCollection();
        $this->articlesAndroid  = $factory->createArticleCollection();
        $this->articlesHardware = $factory->createArticleCollection();

        $this->usersNew         = $factory->createUserCollection();
        $this->usersTopPosters  = $factory->createUserCollection();
        $this->authors          = $factory->createUserCollection();

        $this->articleNewsletter= $factory->createArticle();
        $this->articleJoinTli   = $factory->createArticle();

        parent::__construct();
    }


    public function __invoke() : int
    {
        $this
            ->fxTitle("Loading contents...")
            ->loadContent()

            ->fxTitle("Preparing web article...")
            ->prepareWebArticle();

        return $this->endWithSuccess();
    }


    protected function loadContent() : static
    {
        $this->articlesNew->loadNewOfTheYear(ArticleFormat::ARTICLE);
        $countArticles = $this->articlesNew->count();
        $this->fxOK("📖 $countArticles article(s) loaded");

        $this->newsNew->loadNewOfTheYear(ArticleFormat::NEWS);
        $countNews = $this->newsNew->count();
        $this->fxOK("📰 $countNews news loaded");

        $this->fxOK("➕ " . $countArticles + $countNews . " total contents");

        $this->usersNew->loadNewOfTheYear();
        $countUsers = $this->usersNew->count();
        $this->fxOK("👥 $countUsers new user(s) loaded");

        $this->usersTopPosters->loadTopPosterOfTheYear();
        $countUsers = $this->usersTopPosters->count();
        $this->fxOK("👥 $countUsers top forum poster(s) loaded");

        $this->authors->loadTopAuthorsOfTheYear();
        $countUsers = $this->authors->count();
        $this->fxOK("👥 $countUsers authors(s) loaded");

        $this->tagTli->load(Tag::ID_TURBOLAB_IT);
        $this->fxOK("🏷️ Tag of the article loaded (" . $this->tagTli->getTitle() . ")");

        $this->articlesTli->loadNewOfTheYearWithTag($this->tagTli);
        $countArticles = $this->articlesTli->count();
        $this->fxOK("📁 $countArticles article(s) tagged #" . $this->tagTli->getTitle() . " loaded");

        $this->tagWindows = $this->factory->createTag()->load(Tag::ID_WINDOWS);
        $this->articlesWindows->loadNewOfTheYearWithTag($this->tagWindows, 5);
        $countArticles = $this->articlesWindows->count();
        $this->fxOK("📁 $countArticles article(s) tagged #" . $this->tagWindows->getTitle() . " loaded");

        $this->tagLinux = $this->factory->createTag()->load(Tag::ID_LINUX);
        $this->articlesLinux->loadNewOfTheYearWithTag($this->tagLinux, 5);
        $countArticles = $this->articlesLinux->count();
        $this->fxOK("📁 $countArticles article(s) tagged #" . $this->tagLinux->getTitle() . " loaded");

        $this->tagAndroid = $this->factory->createTag()->load(Tag::ID_ANDROID);
        $this->articlesAndroid->loadNewOfTheYearWithTag($this->tagAndroid, 5);
        $countArticles = $this->articlesAndroid->count();
        $this->fxOK("📁 $countArticles article(s) tagged #" . $this->tagAndroid->getTitle() . " loaded");

        $this->tagHardware = $this->factory->createTag()->load(Tag::ID_HARDWARE);
        $this->articlesHardware->loadNewOfTheYearWithTag($this->tagHardware, 5);
        $countArticles = $this->articlesHardware->count();
        $this->fxOK("📁 $countArticles article(s) tagged #" . $this->tagHardware->getTitle() . " loaded");

        $this->articleNewsletter->load(Article::ID_NEWSLETTER);
        $this->fxOK("📖️ Newsletter article loaded (" . $this->articleNewsletter->getTitle() . ")");

        $this->newsletter->loadRecipients();
        $this->fxOK("📧 Newsletter loaded (" . $this->newsletter->countRecipients() . ") subscriber(s)");

        $this->articleAuthor->load(User::ID_DEFAULT_ADMIN);
        $this->fxOK("🥸 Author of the article loaded (" . $this->articleAuthor->getUsername() . ")");

        $this->articleJoinTli->load(Article::ID_HOW_TO_JOIN);
        $this->fxOK("📖️ How-to-join article loaded (" . $this->articleJoinTli->getTitle() . ")");

        $this->spotlight->load(Image::ID_CHRISTMAS_SPOTLIGHT);
        $this->fxOK("🖼️ Christmas spotlight loaded (" . $this->spotlight->getUrl(ImageSize::REG) . ")");

        $this->output->writeln('');
        $this->articleEditor->loadExistingChristmas();
        if( empty($this->articleEditor->getId()) ) {

            $this->fxInfo("Pre-existing article not found. Generating it now.");

        } else {

            $this->fxInfo("Pre-existing article found! Updating it.");
        }

        return $this;
    }


    protected function prepareWebArticle() : static
    {
        $contentsNewNum = $this->articlesNew->count() +  $this->newsNew->count();
        $currentYear    = (int)now()->format('Y');

        $articleBody =
            $this->twig->render('events/christmas.html.twig', [
                    'Spotlight'                 => $this->spotlight,
                    'contentsNewNum'            => $contentsNewNum,
                    'contentsNewWeeklyAvg'      => $contentsNewNum / 52,
                    'articlesNewNum'            => $this->articlesNew->count(),
                    'newsNewNum'                => $this->newsNew->count(),
                    'Authors'                   => $this->authors,
                    'forumPostsNewNum'          => $this->forumPostRepository->countNewOfTheYear(),
                    'currentYear'               => $currentYear,
                    'nextYear'                  => $currentYear + 1,
                    'publishingResumesOn'       => $this->getPublishingResumesOn($currentYear),
                    'usersNewNum'               => $this->usersNew->count(),
                    'usersTotalNum'             => $this->userRepository->countAllActive(),
                    'ForumNewUsersTopPosters'   => $this->usersNew->getTopPosters(),
                    'forumTopicsNewNum'         => $this->forumTopicRepository->countNewOfTheYear(),
                    'ForumUsersTopPosters'      => $this->usersTopPosters->getTopPosters(),
                    'ArticlesTli'               => $this->articlesTli,
                    'ArticlesWindows'           => $this->articlesWindows,
                    'ArticlesLinux'             => $this->articlesLinux,
                    'ArticlesAndroid'           => $this->articlesAndroid,
                    'ArticlesHardware'          => $this->articlesHardware,
                    'TagTli'                    => $this->tagTli,
                    'TagWindows'                => $this->tagWindows,
                    'TagLinux'                  => $this->tagLinux,
                    'TagAndroid'                => $this->tagAndroid,
                    'TagHardware'               => $this->tagHardware,
                    'ArticleNewsletter'         => $this->articleNewsletter,
                    'Newsletter'                => $this->newsletter,
                    'ArticleJoinTli'            => $this->articleJoinTli
                ]
            );

        $this->articleEditor
            ->setTitle( static::ARTICLE_TITLE . " (edizione $currentYear)" )
            ->addAuthor($this->articleAuthor)
            ->addTag($this->tagTli, $this->articleAuthor)
            ->setFormat(ArticleFormat::ARTICLE)
            ->setBody($articleBody)
            ->setPublishedAt( $this->getPublishingDate($currentYear) )
            ->setPublishingStatus(PublishingStatus::PUBLISHED)
            ->excludeFromPeriodicUpdateList()
            ->save( $this->isNotDryRun(true) );

        if( $this->isDryRun() ) {
            return $this->fxWarning('The web article was NOT saved');
        }

        // after the save, as the editor does: before it, a new article has no ID, no author and isn't published yet, so it
        // got no topic (the 2025 edition). On every run, so that an article left without one gets it
        $this->articleEditor->createCommentsTopicPlaceholder()->save();

        return
            $this
                ->fxOK("Article saved: " . $this->articleEditor->getUrl())
                ->fxOK("💬 Comments: " . $this->articleEditor->getCommentsUrl());
    }


    protected function getPublishingDate(int $year) : DateTimeImmutable
    {
        return new DateTimeImmutable("$year-12-23 00:00:00");
    }


    /**
     * The note at the top of the article: no new articles for the rest of its week, back on the first business day
     * of the next one, as the editions since 2014 have said (2025: out on Tuesday the 23rd, back on Monday the 29th)
     */
    public function getPublishingResumesOn(int $year) : string
    {
        $date = $this->getPublishingDate($year)->modify('next monday');

        while( !$this->articlePlanner->isBusinessDay($date) ) {
            $date = $date->modify('+1 day');
        }

        return $this->dateMagician->intlFormat($date, 'EEEE d MMMM');
    }
}
