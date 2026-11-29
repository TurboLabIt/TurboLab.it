<?php
namespace App\Entity\Cms;

use App\Enum\ImageFormat;
use App\Enum\WatermarkPosition;
use App\Repository\Cms\ImageRepository;
use App\Trait\HashableEntityTrait;
use App\Trait\TitleableEntityTrait;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SortDirection;
use Symfony\Component\Validator\Constraints\NotBlank;


#[ORM\Entity(repositoryClass: ImageRepository::class)]
class Image extends BaseCmsEntity
{
    use TitleableEntityTrait, HashableEntityTrait;
    // overwrite to remove "unique"
    #[ORM\Column(length: self::TITLE_MAX_LENGTH)]
    #[NotBlank]
    protected ?string $title = null;

    #[ORM\Column(length: 5, enumType: ImageFormat::class)]
    protected ?ImageFormat $format = null;

    #[ORM\Column(options: ['default' => false])]
    protected bool $animated = false;

    #[ORM\Column(
        type: Types::SMALLINT, enumType: WatermarkPosition::class,
        options: ['unsigned' => true, 'default' => WatermarkPosition::BOTTOM_LEFT->value]
    )]
    protected WatermarkPosition $watermarkPosition = WatermarkPosition::BOTTOM_LEFT;

    #[ORM\Column(options: ['default' => false])]
    protected bool $reusable = false;

    #[ORM\Column(nullable: true)]
    protected ?DateTimeImmutable $orphanedAt = null;

    #[ORM\OneToMany(mappedBy: 'image', targetEntity: ImageAuthor::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['ranking' => SortDirection::Ascending])]
    protected Collection $authors;

    #[ORM\OneToMany(mappedBy: 'image', targetEntity: ArticleImage::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['ranking' => SortDirection::Ascending])]
    protected Collection $articles;

    #[ORM\OneToMany(mappedBy: 'spotlight', targetEntity: Article::class)]
    #[ORM\OrderBy(['createdAt' => SortDirection::Ascending])]
    protected Collection $spotlightForArticles;


    public function __construct()
    {
        $this->authors              = new ArrayCollection();
        $this->articles             = new ArrayCollection();
        $this->spotlightForArticles = new ArrayCollection();
    }


    public function getFormat() : ?ImageFormat { return $this->format; }

    public function setFormat(ImageFormat $format) : static
    {
        $this->format = $format;
        return $this;
    }


    public function isAnimated() : bool { return $this->animated; }

    public function setAnimated(bool $animated) : static
    {
        $this->animated = $animated;
        return $this;
    }


    public function getWatermarkPosition() : WatermarkPosition { return $this->watermarkPosition; }

    public function setWatermarkPosition(WatermarkPosition $watermarkPosition) : static
    {
        $this->watermarkPosition = $watermarkPosition;
        return $this;
    }

    public function isReusable() : bool { return $this->reusable; }

    public function setReusable(bool $reusable) : static
    {
        $this->reusable = $reusable;
        return $this;
    }


    /**
     * When the image lost its last article: null while an article uses it, and until the next ImagesDelete run
     * (ImageRepository::updateOrphanedAt())
     */
    public function getOrphanedAt() : ?DateTimeImmutable { return $this->orphanedAt; }

    public function setOrphanedAt(?DateTimeImmutable $orphanedAt) : static
    {
        $this->orphanedAt = $orphanedAt;
        return $this;
    }

    /**
     * @return Collection<int, ImageAuthor>
     */
    public function getAuthors() : Collection { return $this->authors;  }

    public function addAuthor(ImageAuthor $author) : static
    {
        $ranking = 0;
        $currentItems = $this->getAuthors();
        foreach($currentItems as $item) {

            if( $item->getUser()->getId() == $author->getUser()->getId() ) {
                return $this;
            }

            $itemRanking    = $item->getRanking();
            $ranking        = max($itemRanking, $ranking);
        }

        $author
            ->setImage($this)
            ->setRanking(++$ranking);

        $this->authors->add($author);

        return $this;
    }

    public function removeAuthor(ImageAuthor $author) : static
    {
        if ($this->authors->removeElement($author)) {
            // set the owning side to null (unless already changed)
            if ($author->getImage() === $this) {
                $author->setImage(null);
            }
        }

        return $this;
    }


    /**
     * @return Collection<int, ArticleImage>
     */
    public function getArticles() : Collection { return $this->articles; }

    public function removeArticle(ArticleImage $article) : static
    {
        if ($this->articles->removeElement($article)) {
            // set the owning side to null (unless already changed)
            if ($article->getImage() === $this) {
                $article->setImage(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Article>
     */
    public function getSpotlightForArticles() : Collection { return $this->spotlightForArticles; }

    public function addCoverForArticle(Article $coverForArticle) : static
    {
        if (!$this->spotlightForArticles->contains($coverForArticle)) {
            $this->spotlightForArticles->add($coverForArticle);
            $coverForArticle->setSpotlight($this);
        }

        return $this;
    }

    public function removeCoverForArticle(Article $coverForArticle) : static
    {
        if ($this->spotlightForArticles->removeElement($coverForArticle)) {
            // set the owning side to null (unless already changed)
            if ($coverForArticle->getSpotlight() === $this) {
                $coverForArticle->setSpotlight(null);
            }
        }

        return $this;
    }
}
