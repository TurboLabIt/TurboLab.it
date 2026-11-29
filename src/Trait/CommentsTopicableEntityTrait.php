<?php
namespace App\Trait;

use App\Entity\PhpBB\Topic;
use App\Enum\CommentsTopicNeedsUpdate;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;


trait CommentsTopicableEntityTrait
{
    #[ORM\ManyToOne(inversedBy: 'articles')]
    #[ORM\JoinColumn(name: 'comments_topic_id', referencedColumnName: 'topic_id')]
    protected ?Topic $commentsTopic = null;

    #[ORM\Column(
        type: Types::SMALLINT, enumType: CommentsTopicNeedsUpdate::class,
        options: ["unsigned" => true, "default" => CommentsTopicNeedsUpdate::NO->value]
    )]
    protected CommentsTopicNeedsUpdate $commentsTopicNeedsUpdate = CommentsTopicNeedsUpdate::NO;


    public function getCommentsTopic() : ?Topic { return $this->commentsTopic; }

    public function setCommentsTopic(?Topic $commentsTopic) : static
    {
        $this->commentsTopic = $commentsTopic;
        return $this;
    }


    public function getCommentsTopicNeedsUpdate() : CommentsTopicNeedsUpdate { return $this->commentsTopicNeedsUpdate; }

    public function setCommentsTopicNeedsUpdate(CommentsTopicNeedsUpdate $commentsTopicNeedsUpdate) : static
    {
        $this->commentsTopicNeedsUpdate = $commentsTopicNeedsUpdate;
        return $this;
    }
}
