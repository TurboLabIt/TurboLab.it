<?php
namespace App\Tests\Editor;

use App\Entity\Cms\Article as ArticleEntity;
use App\Serializer\ArticleSearchNormalizer;
use App\Service\Cms\Article;
use App\Tests\BaseT;
use Meilisearch\Bundle\SearchableObject;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Yaml\Yaml;


/**
 * The document the search index gets for an article, built as the Meilisearch bundle builds it: the `serializer`
 * service, the `searchable` group, SearchableObject::getSearchableArray(). Search filters on `format` and
 * `authorIds`, sorts on `publishedAtTimestamp` and matches `title` and `body` as plain text (ArticleSearchNormalizer);
 * the bundle reads `index_if` (config/packages/meilisearch.yaml) through PropertyAccess, and skips the article when
 * it can't read it. MeilisearchIndexerSubscriber only logs a failed index, so a document that stops building or
 * changes shape (a Serializer, PropertyAccess or PropertyInfo upgrade: Symfony 8.2 rewrote large parts of the three)
 * would leave new and edited articles out of search, or out of its filters, with every page still green.
 */
class ArticleSearchDocumentTest extends BaseT
{
    public function testTheDocumentHoldsWhatSearchReads() : void
    {
        $entity = static::loadQualityTestArticle();

        $document =
            new SearchableObject(
                'articles', 'objectID', $entity, $entity->getId(),
                static::getService('serializer'), ['groups' => [SearchableObject::NORMALIZATION_GROUP]]
            )->getSearchableArray();

        $this->assertEqualsCanonicalizing(['format', 'authorIds', 'publishedAtTimestamp', 'title', 'body'], array_keys($document),
            "The search document must hold exactly the fields of the 'searchable' group");

        // the filters and the sort compare numbers: "format = 1", "authorIds = 2", publishedAtTimestamp:desc
        $this->assertSame($entity->getFormat()->value, $document['format'], "The format must be its backed value, an int");
        $this->assertNotEmpty($document['authorIds']);
        $this->assertTrue(array_is_list($document['authorIds']), "authorIds must be a list");
        $this->assertSame($entity->getAuthorIds(), $document['authorIds']);
        $this->assertContainsOnlyInt($document['authorIds']);
        $this->assertSame($entity->getPublishedAt()->getTimestamp(), $document['publishedAtTimestamp']);

        // the text is matched as plain text (ArticleSearchNormalizer): no markup, the entities the body keeps decoded
        $this->assertSame(ArticleSearchNormalizer::normalizeForIndexing($entity->getTitle()), $document['title']);
        $this->assertStringContainsString(' & ', $document['title']);

        $this->assertMatchesRegularExpression('/<p\b/', $entity->getBody(), "Precondition: the stored body has markup");
        $this->assertStringContainsString('&amp;', $entity->getBody(), "Precondition: the stored body has an entity");
        $this->assertSame(ArticleSearchNormalizer::normalizeForIndexing($entity->getBody()), $document['body']);
        $this->assertSame(strip_tags($document['body']), $document['body'], "The indexed body must hold no markup");
        $this->assertStringNotContainsString('&amp;', $document['body'], "The indexed body must hold no entity");
        $this->assertNotEmpty(trim($document['body']));
    }


    public function testTheBundleCanReadIndexIf() : void
    {
        $arrConfig  = Yaml::parseFile( static::getProjectFilePath('config/packages/meilisearch.yaml') );
        $indexIf    = $arrConfig['meilisearch']['indices'][0]['index_if'];
        $this->assertSame(ArticleEntity::class, $arrConfig['meilisearch']['indices'][0]['class']);

        $entity     = static::loadQualityTestArticle();
        // the service the bundle reads it with (MeilisearchManager::shouldBeIndexed())
        $accessor   = static::getService('property_accessor');
        $this->assertInstanceOf(PropertyAccessorInterface::class, $accessor);

        // unreadable = never indexed, silently
        $this->assertTrue($accessor->isReadable($entity, $indexIf), "The bundle must be able to read '$indexIf' on an article");
        $this->assertTrue($entity->isIndexable(), "Precondition: the quality test article is indexable");
        $this->assertTrue($accessor->getValue($entity, $indexIf));
    }


    protected static function loadQualityTestArticle() : ArticleEntity
    {
        $entity = static::getEntityManager()->find(ArticleEntity::class, Article::ID_QUALITY_TEST);
        static::assertInstanceOf(ArticleEntity::class, $entity);
        static::assertInstanceOf(NormalizerInterface::class, static::getService('serializer'));
        return $entity;
    }
}
