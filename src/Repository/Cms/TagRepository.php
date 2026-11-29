<?php
namespace App\Repository\Cms;

use App\Entity\Cms\Tag;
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
