<?php
namespace App\Tests\Editor;

use App\Entity\Cms\Article as ArticleEntity;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\ArticleEditor;
use App\Service\User;
use App\Tests\BaseT;
use Meilisearch\Bundle\SearchManagerInterface;
use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;


/**
 * The search index follows an article at each save (MeilisearchIndexerSubscriber), without waiting for the nightly
 * reindex: one that may no longer be searched leaves it, and comes back once it may again. On the real index; the
 * article lives in a transaction rolled back after the test, so no page and no other test ever sees it.
 */
class SearchIndexFollowsArticleTest extends BaseT
{
    private const string FIXTURE_TITLE = 'tli-test-search-index-follows-article';

    private ?ArticleEntity $entity = null;


    public function testABlockedArticleLeavesTheIndexAndComesBackOnceReadable() : void
    {
        $article = $this->buildArticle(PublishingStatus::READY_FOR_REVIEW);
        $this->assertTrue($this->isInTheIndex(), "Precondition: an article in review must be searchable");

        $article->setPublishingStatus(PublishingStatus::KO)->save();
        $this->assertFalse($this->isInTheIndex(), "A blocked article must leave the search index at once");

        $article->setPublishingStatus(PublishingStatus::PUBLISHED)->save();
        $this->assertTrue($this->isInTheIndex(), "An article no longer blocked must be searchable again");
    }


    public function testAnArticleBornBlockedNeverEntersTheIndex() : void
    {
        $this->buildArticle(PublishingStatus::KO);
        $this->assertFalse($this->isInTheIndex());
    }


    private function buildArticle(PublishingStatus $status) : ArticleEditor
    {
        static::loginAsSystem();
        static::getEntityManager()->getConnection()->beginTransaction();

        $article =
            static::getFactory()->createArticleEditor()
                ->setTitle(self::FIXTURE_TITLE)
                ->setFormat(ArticleFormat::ARTICLE)
                ->setPublishingStatus($status)
                ->addAuthor( static::getUser(User::ID_SYSTEM) );

        $this->entity = $article->getEntity();
        return $article->save();
    }


    private function isInTheIndex() : bool
    {
        $searchManager = static::getService(SearchManagerInterface::class);
        $this->assertInstanceOf(SearchManagerInterface::class, $searchManager);

        // the engine works through its tasks in the order they came: once this one is done, the save's is done too
        $arrResponses = $searchManager->index( static::getArticle()->getEntity() );
        $this->assertNotEmpty($arrResponses, "Precondition: the quality test article is indexable");

        foreach($arrResponses as $arrTasks) {
            foreach($arrTasks as $task) {
                $task->wait(20000);
            }
        }

        $client = static::getService(Client::class);
        $this->assertInstanceOf(Client::class, $client);

        try {
            $client->index( $searchManager->searchableAs(ArticleEntity::class) )->getDocument( $this->entity->getId() );
            return true;

        } catch(ApiException $ex) {

            // anything but "document not found" is a failure of the check, not an answer
            $this->assertSame(404, $ex->getCode(), $ex->getMessage());
            $this->assertSame('document_not_found', $ex->errorCode);
            return false;
        }
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        if( $this->entity !== null ) {
            static::unindexArticles([$this->entity]);
        }

        $this->entity = null;
        parent::tearDown();
    }
}
