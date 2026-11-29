<?php
namespace App\ServiceCollection\PhpBB;

use App\Entity\PhpBB\Topic as TopicEntity;
use App\Repository\PhpBB\TopicRepository;
use App\Service\PhpBB\Topic as TopicService;
use App\ServiceCollection\BaseServiceEntityCollection;


class TopicCollection extends BaseServiceEntityCollection
{
    const string ENTITY_CLASS = TopicService::ENTITY_CLASS;


    #[\Override]
    public function getRepository() : TopicRepository { return $this->em->getRepository(TopicEntity::class); }


    public function loadLatest(?int $num = null) : static
    {
        $arrTopics = $this->getRepository()->findLatest($num);
        return $this->setEntities($arrTopics);
    }


    public function loadLatestForNewsletter() : static
    {
        $arrTopics = $this->getRepository()->findLatestForNewsletter();
        return $this->setEntities($arrTopics);
    }


    public function loadRandom(?int $num = null) : static
    {
        $arrTopics = $this->getRepository()->getRandomComplete($num);
        return $this->setEntities($arrTopics);
    }


    public function createService(?TopicEntity $entity = null) : TopicService { return $this->factory->createTopic($entity); }

    #[\Override]
    public function current() : ?TopicService { return parent::current(); }
}
