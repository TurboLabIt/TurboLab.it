<?php
namespace App\Repository\Cms;

use App\Entity\Cms\ArticleTag;
use App\Entity\Cms\Tag;
use App\Enum\PublishingStatus;
use App\Repository\BaseRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use SortDirection;


class TagRepository extends BaseRepository
{
    const string ENTITY_CLASS                   = Tag::class;
    const string DEFAULT_ORDER_BY               = 't.title';
    const SortDirection DEFAULT_ORDER_DIRECTION = SortDirection::Ascending;


    #[\Override]
    protected function getQueryBuilderComplete() : QueryBuilder
    {
        return
            $this->getQueryBuilder()
                //
                ->leftJoin('t.articles', 'articlesJunction')
                ->leftJoin('articlesJunction.article', 'article')
                // articles authors
                ->leftJoin('article.authors', 'articleAuthorsJunction')
                ->leftJoin('articleAuthorsJunction.user', 'articleUser')
                // articles tags
                ->leftJoin('article.tags', 'articleTagsJunction')
                ->leftJoin('articleTagsJunction.tag', 'articleTag')
                //
                ->addSelect(
                    'articlesJunction', 'article',
                    'articleAuthorsJunction', 'articleUser',
                    'articleTagsJunction', 'articleTag'
                );
    }


    public function findLatest(?int $num = null) : array
    {
        $qb = $this->getQueryBuilder()->orderBy('t.updatedAt', SortDirection::Descending);

        if( !empty($num) ) {
            $qb->setMaxResults($num);
        }

        return
            $qb
                ->getQuery()
                ->getResult();
    }


    public function findByTitle(string $title) : ?Tag
    {
        $termToSearch = trim($title);
        if( empty($termToSearch) ) {
            return null;
        }

        $termToSearch = mb_strtolower($termToSearch);

        return
            $this->getQueryBuilder()
                ->andWhere('t.title = :title')
                    ->setParameter('title', $termToSearch)
                ->getQuery()
                ->getOneOrNullResult();
    }


    public function search(null|string|array $title, bool $replaceReplacedWithReplacement) : array
    {
        if( empty($title) ) {
            return [];
        }

        $queryBuilder = $this->getQueryBuilder();
        $whereCondition = '';
        $arrTitles = is_array($title) ? $title : [$title];

        foreach($arrTitles as $key => $termToSearch) {

            $termToSearch = trim($termToSearch);
            if( empty($termToSearch) ) {
                continue;
            }

            if( !empty($whereCondition) ) {
                $whereCondition .= ' OR ';
            }

            $whereCondition .= "t.title LIKE :title$key";
            $queryBuilder->setParameter("title$key", '%' . $this->prepareParamForLikeCondition($termToSearch) . '%');
        }

        if( empty($whereCondition) ) {
            return [];
        }

        $arrTags =
            $queryBuilder
                ->andWhere($whereCondition)
                ->orderBy('t.ranking', SortDirection::Descending)
                ->getQuery()->getResult();

        return $replaceReplacedWithReplacement ? $this->replaceReplacedWithReplacement($arrTags) : $arrTags;
    }


    public function findPopular(?int $num = null) : array
    {
        $arrParams      = [];
        $arrParamsTypes = [];
        $sqlQuery       = "SELECT tag_id FROM article_tag GROUP BY tag_id HAVING COUNT(1) > 1 ORDER BY COUNT(1) DESC";

        if( !empty($num) ) {

            $sqlQuery .= " LIMIT :limit";
            $arrParams["limit"]         = $num;
            $arrParamsTypes["limit"]    = ParameterType::INTEGER;
        }

        $arrIds = $this->getIdsFromSqlQuery($sqlQuery, $arrParams, $arrParamsTypes);

        return $this->getById($arrIds);
    }


    /**
     * The tags whose page a search engine can index: the page of a replaced tag redirects to its replacement's, and one
     * that lists no article says noindex (templates/archive/index.html.twig). It lists the articles of
     * ArticleRepository::findByTag(): published, and not due later
     */
    public function findForSitemap() : array
    {
        return
            $this->getQueryBuilder()
                ->andWhere('t.replacement IS NULL')
                ->andWhere('
                    EXISTS(
                        SELECT 1 FROM ' . ArticleTag::class . ' articleJunction
                        JOIN articleJunction.article article
                        WHERE
                            articleJunction.tag = t AND
                            article.publishingStatus = :publishingStatus AND article.publishedAt <= CURRENT_TIMESTAMP()
                    )
                ')
                    ->setParameter('publishingStatus', PublishingStatus::PUBLISHED)
                ->getQuery()
                ->getResult();
    }


    protected function replaceReplacedWithReplacement(array $arrTags) : array
    {
        $arrTagsWithoutReplaced = [];

        foreach($arrTags as $id => $tag) {

            if( !$tag instanceof Tag ) {
                continue;
            }

            $id = (string)$id;

            if( array_key_exists($id, $arrTagsWithoutReplaced) ) {
                continue;
            }

            $replacement = $tag->getReplacement();
            if( empty($replacement) ) {

                $arrTagsWithoutReplaced[$id] = $tag;
                continue;
            }

            $idReplacement = (string)$replacement->getId();
            if( array_key_exists($idReplacement, $arrTagsWithoutReplaced) ) {
                continue;
            }

            $arrTagsWithoutReplaced[$idReplacement] = $replacement;
        }

        return $arrTagsWithoutReplaced;
    }
}
