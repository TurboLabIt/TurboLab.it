<?php
namespace App\ServiceCollection\Cms;

use App\Serializer\ArticleSearchNormalizer;
use App\Service\Cms\Article;
use App\Service\Cms\Tag;
use App\Service\Cms\Tag as TagService;
use App\Entity\Cms\Article as ArticleEntity;
use App\Entity\Cms\Tag as TagEntity;
use App\Enum\ArticleFormat;
use App\Service\Factory;
use DateInvalidOperationException;
use DateTimeImmutable;
use Meilisearch\Bundle\SearchManagerInterface;

use function Symfony\Component\Clock\now;


class ArticleCollection extends BaseArticleCollection
{
    const int TRENDING_DAYS = 10;
    // few enough that the sidebar sticky ad, which comes after them, is reached early
    const int SIDEBAR_MAX_ARTICLES = 3;


    public function __construct(Factory $factory, protected SearchManagerInterface $searchService)
    {
        parent::__construct($factory);
    }


    /** every published article but the newsletters: their pages say noindex (Article::getMetaRobots()) */
    public function loadForSitemap() : static
    {
        $arrArticles =
            array_filter(
                $this->getRepository()->findAllPublished(), fn(ArticleEntity $article) => !$article->isNewsletter()
            );

        return $this->setEntities($arrArticles);
    }


    public function loadLatestPublished(?int $page = 1) : static
    {
        $arrArticles = $this->getRepository()->findLatestPublished($page);
        return $this->setEntities($arrArticles);
    }


    public function loadSideBarOf(Article $article) : static
    {
        $this->loadLatestPublished();

        $sideArticlesNum    = $article->textLengthIndex() / 10;
        $sideArticlesNum    = min($sideArticlesNum, static::SIDEBAR_MAX_ARTICLES);

        $arrFilteredArticles = [];
        foreach($this->arrData as $articleInSetId => $articleInSet) {

            if( $articleInSetId == $article->getId() || $articleInSet->isNewsletter() ) {
                continue;
            }

            $arrFilteredArticles[$articleInSetId] = $articleInSet;

            if( count($arrFilteredArticles) >= $sideArticlesNum ) {
                break;
            }
        }

        $this->arrData = $arrFilteredArticles;

        return $this;
    }


    public function loadLatestUpdatedListable(?int $page = 1) : static
    {
        $arrArticles = $this->getRepository()->findLatestUpdated($page);
        return $this->setEntities($arrArticles);
    }


    public function loadDrafts(?int $page = 1) : static
    {
        $arrArticles = $this->getRepository()->findDrafts($page);
        return $this->setEntities($arrArticles);
    }


    public function loadLatestReadyForReview(?int $page = 1) : static
    {
        $arrArticles = $this->getRepository()->findLatestReadyForReview($page);
        return $this->setEntities($arrArticles);
    }


    public function loadByTag(TagEntity|TagService $tag, ?int $page = 1) : static
    {
        $tag = $tag instanceof TagService ? $tag->getEntity() : $tag;
        $paginator = $this->getRepository()->findByTag($tag, $page) ?? [];
        return $this->setEntities($paginator);
    }


    public function loadLatestForNewsletter() : static
    {
        $arrArticles = $this->getRepository()->findLatestForNewsletter();
        return $this->setEntities($arrArticles);
    }


    // the articles out by $until that come after the newest one shared: published later, or at the same time with a greater ID
    public function loadLatestForSocialSharing(DateTimeImmutable $sharedUntil, int $sharedUntilId, DateTimeImmutable $until) : static
    {
        $arrArticles = $this->getRepository()->findLatestForSocialSharing($sharedUntil, $sharedUntilId, $until);
        return $this->setEntities($arrArticles);
    }


    public function loadLatestNewsPublished(?int $page = 1) : static
    {
        $arrArticles = $this->getRepository()->findLatestNewsPublished($page);
        return $this->setEntities($arrArticles);
    }


    public function loadLatestSecurityNews(?int $num = null) : static
    {
        $arrArticles = $this->getRepository()->findLatestSecurityNews($num);
        return $this->setEntities($arrArticles);
    }


    public function loadTopViews(?int $page = 1, ?int $maxDaysAgo = null) : static
    {
        $arrArticles = $this->getRepository()->findTopViews($page, $maxDaysAgo);
        return $this->setEntities($arrArticles);
    }


    public function loadTopTopComments(?int $page = 1, ?int $maxDaysAgo = null) : static
    {
        $arrArticles = $this->getRepository()->findTopComments($page, $maxDaysAgo);
        return $this->setEntities($arrArticles);
    }


    public function loadTrending(?int $page = 1, int $maxDaysAgo = self::TRENDING_DAYS) : static
    {
        $arrArticles = $this->getRepository()->findTrending($maxDaysAgo, $page);
        return $this->setEntities($arrArticles);
    }


    public function loadGuidesForAuthors() : static
    {
        $this->loadComplete([
            Article::ID_ABOUT_US, Article::ID_ISSUE_REPORT, Article::ID_FORUM_IMAGES, Article::ID_HOW_TO_JOIN,

            // general writing
            Article::ID_AUTHOR_GUIDE_SIGN_ARTICLES, Article::ID_AUTHOR_GUIDE_POLICY_AI,
            Article::ID_AUTHOR_GUIDE_SPOTLIGHT,

            // news writing
            Article::ID_AUTHOR_GUIDE_NEWS_WRITE, Article::ID_AUTHOR_GUIDE_NEWS_INSERT,

            // article writing
            Article::ID_AUTHOR_GUIDE_ARTICLE_WRITE, Article::ID_AUTHOR_GUIDE_ARTICLE_INSERT,
        ]);

        $this->filterIfNotEmptyResult( fn(Article $article) => $article->isPublished() );
        return $this;
    }


    public function loadPrevNextArticle(Article $article) : static
    {
        $arrArticles = $this->getRepository()->getPrevNextArticle( $article->getEntity() );
        return $this->setEntities($arrArticles);
    }


    public function loadRandom(?int $num = null) : static
    {
        $arrArticles = $this->getRepository()->getRandomComplete($num);
        return $this->setEntities($arrArticles);
    }


    public function loadFirstAndLastPublished() : static
    {
        $arrArticles = $this->getRepository()->getFirstAndLastPublished();
        return $this->setEntities($arrArticles);
    }


    public function loadByPublishedDateInterval(DateTimeImmutable $startDate, DateTimeImmutable $endDate, ?int $maxDaysApart = 45) : static
    {
        if( $startDate > $endDate || ( !empty($maxDaysApart) && $startDate->diff($endDate)->days > $maxDaysApart )
        ) {
            throw new DateInvalidOperationException();
        }

        $arrArticles = $this->getRepository()->getByPublishedDateInterval($startDate, $endDate);
        return $this->setEntities($arrArticles);
    }


    // Google News ignores anything older than two days
    public function loadForNewsSitemap() : static
    {
        return $this->loadByPublishedDateInterval(now('-2 days'), now());
    }


    public function loadLatestForLinkPicker(?int $format = null, ?int $authorId = null) : static
    {
        $arrArticles = $this->getRepository()->getLatestForLinkPicker($format, $authorId);
        return $this->setEntities($arrArticles);
    }


    public function loadSerp(string $termToSearch, ?int $format = null, ?int $authorId = null, ?string $sort = null) : static
    {
        $termToSearchNormalized     = ArticleSearchNormalizer::normalizeForIndexing($termToSearch);
        $termToSearchNoStopWords    = $this->factory->getStopWords()->removeFromSting($termToSearchNormalized);

        $searchParams = [];
        $filters = [];
        // the number the request sent (SearchController), unchecked: an unknown one finds nothing
        if( $format !== null ) {
            $filters[] = "format = $format";
        }
        if( $authorId !== null ) {
            $filters[] = "authorIds = $authorId";
        }
        if( !empty($filters) ) {
            $searchParams['filter'] = $filters;
        }

        if( $sort === 'date' ) {
            $searchParams['sort'] = ['publishedAtTimestamp:desc'];
        }

        $arrSearchResult = $this->searchService->search(ArticleEntity::class, $termToSearchNoStopWords, $searchParams);

        // we could setEntities($arrArticles) directly...
        // ... but then there would be no tags loaded => n+1 queries to generate the URLs
        $arrIds = [];
        foreach($arrSearchResult->getHits() as $article) {
            $arrIds[] = $article->getId();
        }

        $arrArticles = $this->getRepository()->getByIdComplete($arrIds);
        return $this->setEntities($arrArticles);
    }


    public function loadPeriodicUpdateList(?int $page = 1) : static
    {
        $arrArticles = $this->getRepository()->findPeriodicUpdateList($page);
        return $this->setEntities($arrArticles);
    }


    public function loadUbuntuRefreshList(?int $page = 1) : static
    {
        $arrArticles = $this->getRepository()->findUbuntuRefreshList($page);
        return $this->setEntities($arrArticles);
    }


    public function loadForScheduling() : static
    {
        $arrArticles = $this->getRepository()->findForScheduling();
        return $this->setEntities($arrArticles);
    }


    public function loadNewOfTheYear(null|ArticleFormat|array $format = null) : static
    {
        $articles = $this->getRepository()->findNewOfTheYear($format);
        return $this->setEntities($articles);
    }


    public function loadNewOfTheYearWithTag(Tag $tag, ?int $num = null) : static
    {
        $this->loadNewOfTheYear();
        $this->filter(fn(Article $article) => $article->hasTag($tag));

        if( !empty($num) ) {
            $this->arrData = $this->getItems($num);
        }

        return $this;
    }


    #[\Override]
    public function current() : ?Article { return parent::current(); }

    #[\Override]
    public function get(mixed $key) : ?Article { return parent::get($key); }
}
