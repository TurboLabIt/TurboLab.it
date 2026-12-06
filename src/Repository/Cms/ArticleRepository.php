<?php
namespace App\Repository\Cms;

use App\Command\ChristmasArticleGeneratorCommand;
use App\Entity\Cms\Article;
use App\Entity\Cms\Tag;
use App\Entity\Cms\Visit;
use App\Entity\PhpBB\User;
use App\Enum\ArticleFormat;
use App\Enum\CommentsTopicNeedsUpdate;
use App\Enum\PublishingStatus;
use App\Repository\BaseRepository;
use App\Service\Cms\Paginator;
use App\Service\Newsletter;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use Doctrine\ORM\Tools\Pagination\WindowPage;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function Symfony\Component\Clock\now;


class ArticleRepository extends BaseRepository
{
    const string ENTITY_CLASS       = Article::class;
    const string DEFAULT_ORDER_BY   = 't.publishedAt';

    //<editor-fold defaultstate="collapsed" desc="*** 🍹 Class properties ***">
    protected int $itemsPerPage;
    //</editor-fold>


    public function __construct(ManagerRegistry $registry, Paginator $paginator)
    {
        parent::__construct($registry);
        $this->itemsPerPage = $paginator->getItemsPerPageNum();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 👷 Query Builders ***">
    #[\Override]
    protected function getQueryBuilderComplete() : QueryBuilder
    {
        return
            parent::getQueryBuilderComplete()
                //spotlight
                ->leftJoin('t.spotlight', 'spotlight')
                // authors
                ->leftJoin('t.authors', 'authorsJunction')
                ->leftJoin('authorsJunction.user', 'user')
                // tags
                ->leftJoin('t.tags', 'tagsJunction')
                ->leftJoin('tagsJunction.tag', 'tag')
                // files
                //->leftJoin('t.files', 'filesJunction')
                //->leftJoin('filesJunction.file', 'file')
                // comments
                ->leftJoin('t.commentsTopic', 'commentsTopic')
                //
                ->addSelect('spotlight', 'authorsJunction', 'user', 'tagsJunction', 'tag',/* 'filesJunction', 'file',*/ 'commentsTopic');
    }


    protected function getQueryBuilderCompleteWherePublishingStatus(
        array|PublishingStatus $publishingStatus = PublishingStatus::PUBLISHED, bool $excludeUpcoming = true
    ) : QueryBuilder
    {
        return $this->addWherePublishingStatus($this->getQueryBuilderComplete(), $publishingStatus, $excludeUpcoming);
    }


    protected function addWherePublishingStatus(
        QueryBuilder $queryBuilder, array|PublishingStatus $publishingStatus = PublishingStatus::PUBLISHED,
        bool $excludeUpcoming = true
    ) : QueryBuilder
    {
        if( is_array($publishingStatus) ) {

            $queryBuilder->andWhere('t.publishingStatus IN(:publishingStatus)');

        } else {

            $queryBuilder->andWhere('t.publishingStatus = :publishingStatus');
        }

        $queryBuilder->setParameter('publishingStatus', $publishingStatus);

        if($excludeUpcoming) {
            $queryBuilder->andWhere('t.publishedAt <= CURRENT_TIMESTAMP()');
        }

        return $queryBuilder;
    }


    /**
     * One page of a listing ($page empty: the first one). The paginator counts the articles, not the rows the joins
     * of getQueryBuilderComplete() multiply them into; the total, for the page numbers, is getTotalCount()
     */
    protected function paginate(QueryBuilder $queryBuilder, ?int $page) : WindowPage
    {
        $window = Window::fromPageNumberAndSize($page ?: 1, $this->itemsPerPage);
        return new OffsetPaginator()->paginate($queryBuilder, $window);
    }


    /**
     * The first article of a query from getQueryBuilderComplete(), with all its authors and tags: a setMaxResults(1)
     * would limit the rows its joins multiply each article into, and the article would come with those of the first
     * row only. A caller that adds an author or a tag to it and saves would then insert one it already has
     */
    protected function findFirst(QueryBuilder $queryBuilder) : ?Article
    {
        return array_first( new OffsetPaginator()->paginate($queryBuilder, new Window(0, 1))->getItems() );
    }
    //</editor-fold>


    public function findLatestPublished(?int $page = 1) : ?WindowPage
        { return $this->paginate($this->getQueryBuilderCompleteWherePublishingStatus(), $page); }


    public function findLatestUpdated(?int $page = 1) : ?WindowPage
    {
        // articles by `system`
        $arrArticleIdBySystem =
            $this->sqlQueryExecute(
            "SELECT DISTINCT article_id FROM article_author WHERE user_id = :authorId", [
                'authorId' => \App\Service\User::ID_SYSTEM
            ])->fetchFirstColumn();

        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::LISTABLE, false)
                ->andWhere('t.id NOT IN(:articleIdBySystem)')
                    ->setParameter('articleIdBySystem', $arrArticleIdBySystem)
                ->orderBy('t.updatedAt', SortDirection::Descending);

        return $this->paginate($query, $page);
    }


    public function findAllPublished() : array
    {
        return
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                ->getQuery()
                ->getResult();
    }


    // $format is the number the request sent (SearchController), unchecked: an unknown one finds nothing
    public function getLatestForLinkPicker(?int $format = null, ?int $authorId = null, int $limit = 10) : WindowPage
    {
        $qb = $this->getQueryBuilderCompleteWherePublishingStatus();

        if( $format !== null ) {
            $qb->andWhere('t.format = :format')->setParameter('format', $format);
        }

        if( !empty($authorId) ) {

            $arrArticleIds =
                $this->sqlQueryExecute(
                    "SELECT DISTINCT article_id FROM article_author WHERE user_id = :authorId",
                    ['authorId' => $authorId]
                )->fetchFirstColumn();

            $qb->andWhere('t.id IN (:ids)')
                ->setParameter('ids', empty($arrArticleIds) ? [0] : $arrArticleIds);
        }

        $qb->orderBy('t.updatedAt', SortDirection::Descending);

        return new OffsetPaginator()->paginate($qb, new Window(0, $limit));
    }


    public function findByTag(Tag $tag, ?int $page = 1) : ?WindowPage
    {
        // we need to extract "having at least this tag" first
        // otherwise, the call to getQueryBuilderComplete() would load ONLY "this tag" in the articles,
        // excluding other tags. This would also screw Article->getUrl(). Example of the bug:
        // "Come dis/iscriversi dalla newsletter" /newsletter-turbolab.it-1349/something-402
        // when listed in https://turbolab.it/turbolab.it-1
        // had the wrong URL /turbolab.it-1/something-402
        $qb =
            $this->getQueryBuilderCompleteFromSqlQuery(
                "SELECT DISTINCT article_id FROM article_tag WHERE tag_id = :tagId",
                [ "tagId" => $tag->getId() ]
            );

        if( empty($qb) ) {
            return null;
        }

        return $this->paginate($this->addWherePublishingStatus($qb), $page);
    }


    public function countByAuthor(User $author, ?PublishingStatus $publishingStatus = null) : int
    {
        if( $publishingStatus === null ) {

            return
                $this->countFromSqlQuery(
                    "SELECT COUNT(DISTINCT article_id) FROM article_author WHERE user_id = :authorId",
                    [ "authorId" => $author->getId() ]
                );
        }

        return
            $this->countFromSqlQuery("
                SELECT COUNT(DISTINCT article_author.article_id) FROM article_author
                INNER JOIN article ON article_author.article_id = article.id
                WHERE
                    user_id = :authorId AND
                    publishing_status = :publishingStatus
                ",
                [
                    "authorId"          => $author->getId(),
                    "publishingStatus"  => $publishingStatus->value
                ]
            );
    }


    // already published (a scheduled article doesn't count yet) in the last $months months
    public function countRecentlyPublishedByAuthor(User $author, int $months) : int
    {
        return
            $this->countFromSqlQuery("
                SELECT COUNT(DISTINCT article_author.article_id) FROM article_author
                INNER JOIN article ON article_author.article_id = article.id
                WHERE
                    user_id = :authorId AND
                    publishing_status = :publishingStatus AND
                    published_at BETWEEN NOW() - INTERVAL :months MONTH AND NOW()
                ",
                [
                    "authorId"          => $author->getId(),
                    "publishingStatus"  => PublishingStatus::PUBLISHED->value,
                    "months"            => $months
                ],
                [ "months" => ParameterType::INTEGER ]
            );
    }


    public function findByAuthor(
        User $author, ?int $page = 1, array|PublishingStatus $publishingStatus = PublishingStatus::PUBLISHED
    ) : ?WindowPage
    {
        // we need to extract "having at least this author" first
        // otherwise, the call to getQueryBuilderComplete() would load ONLY "this author" in the articles,
        // excluding other authors.
        $qb =
            $this->getQueryBuilderCompleteFromSqlQuery(
                "SELECT DISTINCT article_id FROM article_author WHERE user_id = :authorId",
                [ "authorId" => $author->getId() ]
            );

        if( empty($qb) ) {
            return null;
        }

        return $this->paginate($this->addWherePublishingStatus($qb, $publishingStatus, false), $page);
    }


    public function findDrafts(?int $page = 1) : ?WindowPage
    {
        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::DRAFT, false)
                ->orderBy('t.updatedAt', SortDirection::Descending);

        return $this->paginate($query, $page);
    }


    // every draft of the author, in one go: nothing to paginate (same for findInReviewByAuthor(), findKoByAuthor())
    public function findDraftsByAuthor(User $author) : ?array
    {
        // we need to extract "having at least this author" first
        // otherwise, the call to getQueryBuilderComplete() would load ONLY "this author" in the articles,
        // excluding other authors.
        $qb =
            $this->getQueryBuilderCompleteFromSqlQuery(
                "SELECT DISTINCT article_id FROM article_author WHERE user_id = :authorId",
                [ "authorId" => $author->getId() ]
            );

        if( empty($qb) ) {
            return null;
        }

        return
            $this->addWherePublishingStatus($qb, PublishingStatus::DRAFT, false)
                ->orderBy('t.views', SortDirection::Descending)
                ->getQuery()->getResult();
    }


    public function findInReviewByAuthor(User $author) : ?array
    {
        // we need to extract "having at least this author" first
        // otherwise, the call to getQueryBuilderComplete() would load ONLY "this author" in the articles,
        // excluding other authors.
        $qb =
            $this->getQueryBuilderCompleteFromSqlQuery(
                "SELECT DISTINCT article_id FROM article_author WHERE user_id = :authorId",
                [ "authorId" => $author->getId() ]
            );

        if( empty($qb) ) {
            return null;
        }

        return
            $this->addWherePublishingStatus($qb, PublishingStatus::READY_FOR_REVIEW, false)
                ->orderBy('t.views', SortDirection::Descending)
                ->getQuery()->getResult();
    }


    public function findLatestPublishedByAuthor(User $author) : ?array
    {
        $arrLatestArticles = [];

        // we need to extract "having at least this author" first
        // otherwise, the call to getQueryBuilderComplete() would load ONLY "this author" in the articles,
        // excluding other authors.
        $qb =
            $this->getQueryBuilderCompleteFromSqlQuery(
                "SELECT DISTINCT article_id FROM article_author WHERE user_id = :authorId",
                [ "authorId" => $author->getId() ]
            );

        if( empty($qb) ) {
            return null;
        }

        // upcoming (all)
        $upcomingArticles =
            $this->addWherePublishingStatus(clone $qb, PublishingStatus::PUBLISHED, false)
                ->andWhere('t.publishedAt IS NOT NULL AND t.publishedAt > CURRENT_TIMESTAMP()')
                ->orderBy('t.publishedAt', SortDirection::Descending)
                ->getQuery()->getResult();

        foreach($upcomingArticles as $article) {

            $articleId = (string)$article->getId();
            $arrLatestArticles[$articleId] = $article;
        }


        // published in the past (latest)
        $pastPublishedArticles =
            $this->addWherePublishingStatus($qb)
                ->orderBy('t.publishedAt', SortDirection::Descending)
                ->getQuery()->getResult();

        $maxPublishedToAdd = 10;
        foreach($pastPublishedArticles as $article) {

            $articleId = (string)$article->getId();

            if( array_key_exists($articleId, $arrLatestArticles) ) {
                continue;
            }

            $arrLatestArticles[$articleId] = $article;

            $maxPublishedToAdd--;

            if( $maxPublishedToAdd === 0 ) {
                break;
            }
        }

        return $arrLatestArticles;
    }


    public function findKoByAuthor(User $author) : ?array
    {
        // we need to extract "having at least this author" first
        // otherwise, the call to getQueryBuilderComplete() would load ONLY "this author" in the articles,
        // excluding other authors.
        $qb =
            $this->getQueryBuilderCompleteFromSqlQuery(
                "SELECT DISTINCT article_id FROM article_author WHERE user_id = :authorId",
                [ "authorId" => $author->getId() ]
            );

        if( empty($qb) ) {
            return null;
        }

        return
            $this->addWherePublishingStatus($qb, PublishingStatus::KO, false)
                ->orderBy('t.updatedAt', SortDirection::Descending)
                ->getQuery()->getResult();
    }


    public function findLatestReadyForReview(?int $page = 1) : ?WindowPage
    {
        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::READY_FOR_REVIEW, false)
                //->andWhere('t.updatedAt >= :dateLimit')
                    //->setParameter('dateLimit', (new DateTimeImmutable())->modify('-45 days') )
                ->orderBy('t.updatedAt', SortDirection::Ascending);

        return $this->paginate($query, $page);
    }


    public function findLatestForNewsletter() : array
    {
        $sqlSelect = "
            SELECT id FROM " . $this->getTableName() . "
            WHERE
              published_at BETWEEN DATE_SUB(NOW(),INTERVAL 1 WEEK) AND NOW() AND
              title NOT LIKE '" . Newsletter::TITLE . "%'
            ";

        foreach(Newsletter::FORBIDDEN_WORDS as $word) {
            $sqlSelect .= " AND title NOT LIKE '%$word%' AND abstract NOT LIKE '%$word%'";
        }

        $qb = $this->getQueryBuilderCompleteFromSqlQuery($sqlSelect);

        if( empty($qb) ) {
            return [];
        }

        return
            $this->addWherePublishingStatus($qb)
                ->orderBy('t.views', SortDirection::Descending)
                ->getQuery()
                ->getResult();
    }


    /**
     * The published articles out by $until that come after the newest one already shared, ($sharedUntil, $sharedUntilId):
     * published later, or at the same time with a greater ID. In the order they are shared, so that the ID tells apart the
     * articles out at the same time. See https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md
     */
    public function findLatestForSocialSharing(DateTimeImmutable $sharedUntil, int $sharedUntilId, DateTimeImmutable $until) : array
    {
        // publishedAt is a DATETIME, the wall clock of the default time zone: a bound in another one (a record read back
        // with its own offset) is moved there first, or Doctrine would write the bound's own wall clock
        $timeZone = new \DateTimeZone( date_default_timezone_get() );

        return
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                ->andWhere('(t.publishedAt > :sharedUntil OR (t.publishedAt = :sharedUntil AND t.id > :sharedUntilId))')
                    ->setParameter('sharedUntil', $sharedUntil->setTimezone($timeZone))
                    ->setParameter('sharedUntilId', $sharedUntilId)
                ->andWhere('t.publishedAt <= :until')
                    ->setParameter('until', $until->setTimezone($timeZone))
                ->orderBy('t.publishedAt', SortDirection::Ascending)
                ->addOrderBy('t.id', SortDirection::Ascending)
                ->getQuery()
                ->getResult();
    }


    public function findLatestNewsPublished(?int $page = 1) : ?WindowPage
    {
        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus()
                ->andWhere('t.format = :formatNews')
                    ->setParameter('formatNews', ArticleFormat::NEWS);

        return $this->paginate($query, $page);
    }


    public function findLatestSecurityNews(?int $num = null) : ?WindowPage
    {
        $num ??= $this->itemsPerPage;

        // we need to extract "having at least this tag" first
        // otherwise, the call to getQueryBuilderComplete() would load ONLY "this tag" in the articles,
        // excluding other tags. This would also screw Article->getUrl()
        $qb =
            $this->getQueryBuilderCompleteFromSqlQuery("
            SELECT DISTINCT article_id FROM article_tag WHERE tag_id = :securityTagId AND article_id NOT IN(
              SELECT article_id FROM article_tag WHERE tag_id = :sponsorTagId
            )", [
                "securityTagId" => \App\Service\Cms\Tag::ID_SECURITY,
                "sponsorTagId"  => \App\Service\Cms\Tag::ID_SPONSOR
            ]);

        if( empty($qb) ) {
            return null;
        }

        $query =
            $this->addWherePublishingStatus($qb)
                ->andWhere('t.format = ' . ArticleFormat::NEWS->value);

        return new OffsetPaginator()->paginate($query, new Window(0, $num));
    }


    public function findTopViews(?int $page = 1, ?int $maxDaysAgo = null) : ?WindowPage
    {
        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                ->orderBy('t.views', SortDirection::Descending);

        if( !empty($maxDaysAgo) ) {

            $query
                ->andWhere('t.updatedAt >= :daysAgo')
                    ->setParameter('daysAgo', now("-$maxDaysAgo days"));
        }

        return $this->paginate($query, $page);
    }


    public function findTopComments(?int $page = 1, ?int $maxDaysAgo = null) : ?WindowPage
    {
        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                ->andWhere("t.title NOT LIKE '" . Newsletter::TITLE . "%'")
                ->andWhere('commentsTopic.postNum > 1')
                ->orderBy('commentsTopic.postNum', SortDirection::Descending);

        if( !empty($maxDaysAgo) ) {

            $query
                ->andWhere('t.updatedAt >= :daysAgo')
                ->setParameter('daysAgo', now("-$maxDaysAgo days"));
        }

        return $this->paginate($query, $page);
    }


    public function findTrending(int $maxDaysAgo, ?int $page = 1) : ?WindowPage
    {
        // ranked by visits per day since publication ("velocity"): a fresh article doing well beats an older one with more visits.
        // Visits are counted from the visit table, not t.views: a re-published old article keeps its lifetime views.
        // Every article counts as visible for at least 1 day, or a just-published one would spike to the top
        $minutesVisible = 'TIMESTAMPDIFF(MINUTE, t.publishedAt, CURRENT_TIMESTAMP())';

        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus()
                // PHP's real time, not Symfony's clock: the rest of this query reads MySQL's (CURRENT_TIMESTAMP())
                ->andWhere('t.publishedAt >= :daysAgo')
                    ->setParameter('daysAgo', new DateTimeImmutable("-$maxDaysAgo days"))
                ->addSelect('(
                    SELECT COUNT(visit.id) * 1440 / (CASE WHEN ' . $minutesVisible . ' < 1440 THEN 1440 ELSE ' . $minutesVisible . ' END)
                    FROM ' . Visit::class . ' visit
                    WHERE visit.article = t AND visit.updatedAt >= t.publishedAt
                ) AS HIDDEN viewsPerDay')
                ->orderBy('viewsPerDay', SortDirection::Descending)
                ->addOrderBy('t.publishedAt', SortDirection::Descending)
                ->addOrderBy('t.id', SortDirection::Descending);

        return $this->paginate($query, $page);
    }


    public function getPrevNextArticle(Article $article) : array
    {
        $sqlSelect = "
            SELECT id FROM " . $this->getTableName() . "
            WHERE
                publishing_status = :publishingStatus AND published_at IS NOT NULL AND
                published_at ##OP## :articleDate AND id != :articleId
                ORDER BY published_at ##DIR##
                LIMIT 1
            ";

        $qb =
            $this->getQueryBuilderCompleteFromSqlQuery("
                ( " . str_ireplace(["##OP##", "##DIR##"], ["<", "DESC"], $sqlSelect) . " )
                UNION
                ( " . str_ireplace(["##OP##", "##DIR##"], [">", "ASC"], $sqlSelect) . " )
            ", [
                "publishingStatus"  => PublishingStatus::PUBLISHED->value,
                "articleDate"       => $article->getPublishedAt()->format('Y-m-d H:i:s'),
                "articleId"         => $article->getId(),
            ]);


        if( empty($qb) ) {
            return [];
        }

        $arrResults = $qb->getQuery()->getResult();

        uasort($arrResults, fn(Article $a1, Article $a2) => $a1->getPublishedAt() <=> $a2->getPublishedAt());

        return $arrResults;
    }


    public function getRandomComplete(?int $num = null) : array
    {
        $num ??= $this->itemsPerPage;

        if( $num === 1 ) {

            $sqlQuery = "
                SELECT id FROM ". $this->getTableName() . "
                WHERE
                    publishing_status = " . PublishingStatus::PUBLISHED->value . "
                ORDER BY
                    RAND() LIMIT 1
            ";

            $qb = $this->getQueryBuilderCompleteFromSqlQuery($sqlQuery);

            if( empty($qb) ) {
                return [];
            }

            return $qb->getQuery()->getResult();
        }

        $sqlQueryTemplate = "
            (SELECT id FROM ". $this->getTableName() . " WHERE
                publishing_status = " . PublishingStatus::PUBLISHED->value . " AND
                format = ##FORMAT## ORDER BY RAND() LIMIT ##NUM##)
        ";

        $arrParams = [[
            "##FORMAT##"=> ArticleFormat::ARTICLE->value,
            "##NUM##"   => (int)ceil( $num / 2 )
        ],[
            "##FORMAT##"=> ArticleFormat::NEWS->value,
            "##NUM##"   => (int)floor( $num / 2 )
        ]];

        $sqlQuery = '';
        for($i=0; $i < 2; $i++) {

            $arrQueryParams = $arrParams[$i];
            $sqlQuery .= strtr($sqlQueryTemplate, $arrQueryParams);

            if( $i === 0 ) {
                $sqlQuery .= 'UNION';
            }
        }

        $sqlQuery .= 'ORDER BY RAND()';

        $qb = $this->getQueryBuilderCompleteFromSqlQuery($sqlQuery);

        if( empty($qb) ) {
            return [];
        }

        return $qb->getQuery()->getResult();
    }


    public function getFirstAndLastPublished() : array
    {
        $sqlQueryTemplate = "
            (SELECT id FROM ". $this->getTableName() . " WHERE
                publishing_status = " . PublishingStatus::PUBLISHED->value . " AND
                published_at IS NOT NULL
                ORDER BY published_at ##DIRECTION## LIMIT 1)
        ";

        $arrParams = [[
            "##DIRECTION##" => 'ASC'
        ],[
            "##DIRECTION##" => 'DESC'
        ]];

        $sqlQuery = '';
        for($i=0; $i < 2; $i++) {

            $arrQueryParams = $arrParams[$i];
            $sqlQuery .= str_replace( array_keys($arrQueryParams), $arrQueryParams, $sqlQueryTemplate);

            if( $i === 0 ) {
                $sqlQuery .= 'UNION';
            }
        }

        $qb = $this->getQueryBuilderCompleteFromSqlQuery($sqlQuery);

        if( empty($qb) ) {
            return [];
        }

        $arrEntities = $qb->getQuery()->getResult();
        uasort($arrEntities, fn(Article $a, Article $b) => $a->getPublishedAt() <=> $b->getPublishedAt());

        return $arrEntities;
    }


    /**
     * Returns ['YYYY-MM-DD' => int] — count of articles in PublishingStatus::PUBLISHED whose
     * `published_at` falls on each day in the inclusive range.
     */
    public function getPublishedByDay(\DateTimeInterface $start, \DateTimeInterface $end) : array
    {
        $sql = "
            SELECT
                DATE(article.published_at) AS day,
                COUNT(*) AS cnt
            FROM " . $this->getTableName() . "
            WHERE
                article.published_at BETWEEN :start AND :end AND
                article.publishing_status = " . PublishingStatus::PUBLISHED->value . "
            GROUP BY day
        ";

        $arrParams = ['start' => $start->format('Y-m-d 00:00:00'), 'end' => $end->format('Y-m-d 23:59:59')];

        $arrResult = [];
        foreach( $this->sqlQueryExecute($sql, $arrParams)->fetchAllKeyValue() as $day => $cnt ) {
            $arrResult[(string)$day] = (int)$cnt;
        }

        return $arrResult;
    }


    /**
     * What came out between two dates: the calendar's events and the news sitemap. Never an article whose date is still
     * ahead, as in the other lists: the date only staggers the homepage and social, and the calendar's events know no
     * user (AUTH_IGNORED_ROUTES), so they can't show it to the staff alone
     */
    public function getByPublishedDateInterval(DateTimeImmutable $startDate, DateTimeImmutable $endDate) : array
    {
        return
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED)
                ->andWhere('t.publishedAt >= :lowLimit')
                    ->setParameter('lowLimit', $startDate)
                ->andWhere('t.publishedAt < :highLimit')
                    ->setParameter('highLimit', $endDate)
                ->orderBy('t.publishedAt', SortDirection::Ascending)
                ->getQuery()
                ->getResult();
    }


    #[\Deprecated(message: "No longer in use - https://github.com/TurboLabIt/TurboLab.it/issues/73")]
    public function getSerp(string $termToSearch) : array
    {
        $termToSearch   = preg_replace('/[^a-z0-9_ ]/i', '', $termToSearch);
        $arrTerms       = explode(' ', $termToSearch);

        foreach($arrTerms as $k => $term) {

            $term = trim($term);

            if( empty($term) || mb_strlen($term) < 2 ) {

                unset($arrTerms[$k]);
                continue;
            }

            $arrTerms[$k] = "+$term";
        }

        $termToSearchPrepared = implode(' ', $arrTerms);

        $sqlSelect = "
            SELECT id, MATCH(title) AGAINST(:termToSearch IN BOOLEAN MODE) AS ranking FROM " . $this->getTableName() . "
            WHERE
                MATCH(title) AGAINST(:termToSearch IN BOOLEAN MODE) AND
                publishing_status = " . PublishingStatus::PUBLISHED->value . "
            LIMIT 50
        ";

        $arrIds = $this->sqlQueryExecute($sqlSelect, ['termToSearch' => $termToSearchPrepared])->fetchFirstColumn();
        if( empty($arrIds) ) {
            return [];
        }

        $arrArticles =
            $this->getQueryBuilderComplete()
                ->andWhere('t.id IN (:ids)')
                ->setParameter("ids", $arrIds)
                ->getQuery()
                ->getResult();

        $arrReorder = array_flip($arrIds);
        foreach($arrReorder as $articleId => $value) {

            if( !array_key_exists($articleId, $arrArticles) ) {

                unset($arrReorder[$articleId]);
                continue;
            }

            $arrReorder[$articleId] = $arrArticles[$articleId];
        }

        return $arrReorder;
    }


    public function findPeriodicUpdateList(?int $page = 1) : ?WindowPage
    {
        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false);

        $orX = $query->expr()->orX();

        foreach (['198', '199', '200', '201', '202', '203'] as $yearPrefix) {

            $paramName = "year_prefix_$yearPrefix";
            $query->setParameter($paramName, "%$yearPrefix%");
            $orX->add($query->expr()->like('t.title', ':' . $paramName));
        }

        $currentYear = now()->format('Y');

        $query
            ->andWhere($orX)
            ->andWhere($query->expr()->notLike('t.title', $query->expr()->literal("%$currentYear%")))
            ->andWhere('t.format = ' . ArticleFormat::ARTICLE->value)
            ->andWhere('t.excludedFromPeriodicUpdateList = false')
            ->orderBy('t.views', SortDirection::Descending);

        return $this->paginate($query, $page);
    }


    public function findUbuntuRefreshList(?int $page = 1) : ?WindowPage
    {
        // Ubuntu LTS releases happen every even year in April.
        // Latest LTS YY = current year if even, else current year - 1.
        $year        = (int) now()->format('Y');
        $latestLtsYY = ($year - ($year % 2)) % 100;

        $query =
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                ->andWhere('t.title LIKE :ubuntu')
                    ->setParameter('ubuntu', '%ubuntu%');

        // Title must reference some Ubuntu YY.MM version where YY < latestLtsYY
        // (Ubuntu started with 4.10 in 2004)
        $orX = $query->expr()->orX();
        for ($yy = 4; $yy < $latestLtsYY; $yy++) {

            $paramName = "ubuntu_yy_$yy";
            $query->setParameter($paramName, '%' . sprintf('%02d', $yy) . '.%');
            $orX->add($query->expr()->like('t.title', ':' . $paramName));
        }

        $query
            ->andWhere($orX)
            ->andWhere('t.format = ' . ArticleFormat::ARTICLE->value)
            ->andWhere('t.excludedFromPeriodicUpdateList = false')
            ->orderBy('t.views', SortDirection::Descending);

        return $this->paginate($query, $page);
    }


    public function findForScheduling() : array
    {
        return
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                ->andWhere('t.format = ' . ArticleFormat::ARTICLE->value)
                ->andWhere('t.publishedAt >= :lowLimit')
                    ->setParameter('lowLimit', now('today midnight') )
                ->orderBy('t.publishedAt', SortDirection::Ascending)
                ->getQuery()
                ->getResult();
    }


    /** @return Article[] ordered by publishedAt DESC */
    public function findAllNewsScheduledFrom(DateTimeImmutable $from, ?int $excludeArticleId = null) : array
    {
        $qb =
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                ->andWhere('t.format = ' . ArticleFormat::NEWS->value)
                ->andWhere('t.publishedAt >= :from')
                    ->setParameter('from', $from)
                ->orderBy('t.publishedAt', SortDirection::Descending);

        if( $excludeArticleId !== null ) {
            $qb->andWhere('t.id != :excludeId')
                ->setParameter('excludeId', $excludeArticleId);
        }

        return $qb->getQuery()->getResult();
    }


    public function findCommentsTopicNeedsUpdate() : array
    {
        return
            $this->createQueryBuilder('t', 't.id')
                ->andWhere('t.publishingStatus IN(:visitableStatuses)')
                    ->setParameter('visitableStatuses', PublishingStatus::VISIBLE)
                ->andWhere('t.commentsTopic IS NOT NULL')
                ->andWhere('t.commentsTopicNeedsUpdate = ' . CommentsTopicNeedsUpdate::YES->value)
            ->getQuery()->getResult();
    }


    public function findExistingNewsletterOnTheWeb() : ?Article
    {
        $dateLimit = now('-72 hours');

        return
            $this->findFirst(
                $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                    ->andWhere("t.title LIKE '" . Newsletter::TITLE . "%'")
                    ->andWhere('t.publishedAt >= :dateLimit')
                        ->setParameter('dateLimit', $dateLimit)
                    ->orderBy('t.publishedAt', SortDirection::Descending)
            );
    }


    public function findExistingChristmas() : ?Article
    {
        $decemberStart  = now('first day of December this year 00:00:00');
        $yearEnd        = now('last day of December this year 23:59:59');

        return
            $this->findFirst(
                $this->getQueryBuilderComplete()
                    ->andWhere("t.title LIKE '" . ChristmasArticleGeneratorCommand::ARTICLE_TITLE . "%'")
                    ->andWhere('t.publishedAt >= :decemberStart')
                        ->setParameter('decemberStart', $decemberStart)
                    ->andWhere('t.publishedAt <= :yearEnd')
                        ->setParameter('yearEnd', $yearEnd)
            );
    }


    /**
     * The year's articles out so far, for the Christmas article: never the Christmas article itself (found by its
     * title, as findExistingChristmas() finds it), which carries the TurboLab.it tag and would list and count itself;
     * nor one due later, which from the 23rd, when the Christmas article is out, would show in it before its own date.
     * The command runs every night until the 31st, so each article gets in the night it comes out
     */
    public function findNewOfTheYear(null|ArticleFormat|array $format = null) : array
    {
        $yearStart = now('first day of January this year 00:00:00');

        $query =
            // not $excludeUpcoming: its CURRENT_TIMESTAMP() is MySQL's clock, both bounds here are Symfony's (a test moves it)
            $this->getQueryBuilderCompleteWherePublishingStatus(PublishingStatus::PUBLISHED, false)
                ->andWhere("t.title NOT LIKE '" . Newsletter::TITLE . "%'")
                ->andWhere("t.title NOT LIKE '" . ChristmasArticleGeneratorCommand::ARTICLE_TITLE . "%'")
                ->andWhere('t.publishedAt >= :yearStart')
                    ->setParameter('yearStart', $yearStart)
                ->andWhere('t.publishedAt <= :now')
                    ->setParameter('now', now());

        if( !empty($format) ) {
            $query
                ->andWhere('t.format IN(:publishingFormat)')
                    ->setParameter('publishingFormat', is_array($format) ? $format : [$format]);
        }

        return
            $query
                ->orderBy('t.views', SortDirection::Descending)
                ->getQuery()->getResult();
    }
}
