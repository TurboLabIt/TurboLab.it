<?php
namespace App\Entity\Cms;

use App\Exception\InvalidEnumException;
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
    const int WATERMARK_DISABLED        = 0;
    const int WATERMARK_TOP_LEFT        = 1;
    const int WATERMARK_TOP_RIGHT       = 2;
    const int WATERMARK_BOTTOM_RIGHT    = 3;
    const int WATERMARK_BOTTOM_LEFT     = 4;

    const string FORMAT_JPG     = 'jpg';
    const string FORMAT_PNG     = 'png';
    const string FORMAT_WEBP    = 'webp';
    const string FORMAT_AVIF    = 'avif';
    const string FORMAT_GIF     = 'gif';

    use TitleableEntityTrait, HashableEntityTrait;
    // overwrite to remove "unique"
    #[ORM\Column(length: self::TITLE_MAX_LENGTH)]
    #[NotBlank]
    protected ?string $title = null;

    #[ORM\Column(length: 5)]
    protected ?string $format = null;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    protected bool $animated = false;

    #[ORM\Column(type: Types::SMALLINT, options: ['unsigned' => true, 'default' => Image::WATERMARK_BOTTOM_LEFT])]
    protected int $watermarkPosition = self::WATERMARK_BOTTOM_LEFT;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    protected bool $reusable = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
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


    public static function getFormats() : array
    {
        // the formats images are built (served) in, from best to worst
        return [static::FORMAT_AVIF, static::FORMAT_WEBP, static::FORMAT_PNG, static::FORMAT_JPG];
    }


    public static function getUploadFormats() : array
    {
        // the formats an original can be stored in. GIF is upload-only: GD reads just its first frame,
        // so an animated GIF is served as a still image, built in one of getFormats()
        return [...static::getFormats(), static::FORMAT_GIF];
    }

    public function getFormat() : ?string { return $this->format; }

    public function setFormat(string $format) : static
    {
        if( !in_array($format, static::getUploadFormats() ) ) {
            throw new InvalidEnumException("Invalid image format");
        }

        $this->format = $format;
        return $this;
    }


    public function isAnimated() : bool { return $this->animated; }

    public function setAnimated(bool $animated) : static
    {
        $this->animated = $animated;
        return $this;
    }


    public function getWatermarkPositions() : array
    {
        return [
            static::WATERMARK_DISABLED,
            static::WATERMARK_TOP_LEFT, static::WATERMARK_TOP_RIGHT,
            static::WATERMARK_BOTTOM_RIGHT, static::WATERMARK_BOTTOM_LEFT
        ];
    }

    public function getWatermarkPosition() : int { return $this->watermarkPosition; }

    public function setWatermarkPosition(int $watermarkPosition) : static
    {
        if( !in_array($watermarkPosition, $this->getWatermarkPositions() ) ) {
            throw new InvalidEnumException("Invalid watermark position");
        }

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
