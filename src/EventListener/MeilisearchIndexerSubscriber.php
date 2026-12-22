<?php
namespace App\EventListener;

use App\Entity\Cms\Article;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Meilisearch\Bundle\SearchManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;


#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
class MeilisearchIndexerSubscriber
{
    public function __construct(
        protected SearchManagerInterface $searchManager,
        protected LoggerInterface $logger,
    ) {}


    public function postPersist(PostPersistEventArgs $args) : void
    {
        $this->safeIndex( $args->getObject() );
    }


    public function postUpdate(PostUpdateEventArgs $args) : void
    {
        $entity = $args->getObject();

        // index() only skips an article that may no longer be searched (blocked, for one): the document it already had
        // would stay. The bundle's own listener asks for the removal with a second argument of index(), but the profiler's
        // wrapper of the manager (dev and test) drops it, as of 0.17.0
        if( $entity instanceof Article && !$entity->isIndexable() ) {

            $this->safeRemove($entity);
            return;
        }

        $this->safeIndex($entity);
    }


    public function preRemove(PreRemoveEventArgs $args) : void
    {
        $this->safeRemove( $args->getObject() );
    }


    protected function safeIndex(object $entity) : void
    {
        try {
            $this->searchManager->index($entity);

        } catch(Throwable $ex) {
            $this->logger->error('Meilisearch index failed: ' . $ex->getMessage(), [
                'exception' => $ex, 'entity' => $entity::class
            ]);
        }
    }


    protected function safeRemove(object $entity) : void
    {
        try {
            $this->searchManager->remove($entity);

        } catch(Throwable $ex) {
            $this->logger->error('Meilisearch remove failed: ' . $ex->getMessage(), [
                'exception' => $ex, 'entity' => $entity::class
            ]);
        }
    }
}
