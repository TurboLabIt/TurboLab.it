<?php
namespace App\Trait;

use App\Enum\PublishingStatus;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;


trait PublishableEntityTrait
{
    #[ORM\Column(
        type: Types::SMALLINT, enumType: PublishingStatus::class,
        options: ['unsigned' => true, 'default' => PublishingStatus::DRAFT->value]
    )]
    protected PublishingStatus $publishingStatus = PublishingStatus::DRAFT;

    #[ORM\Column(nullable: true)]
    protected ?DateTimeImmutable $publishedAt = null;

    public function getPublishingStatus() : PublishingStatus { return $this->publishingStatus; }

    public function setPublishingStatus(PublishingStatus $status) : static
    {
        $this->publishingStatus = $status;
        return $this;
    }


    public function getPublishedAt() : ?DateTimeImmutable { return $this->publishedAt; }

    public function setPublishedAt(?DateTimeImmutable $publishedAt) : static
    {
        $this->publishedAt = $publishedAt;
        return $this;
    }
}
