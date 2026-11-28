<?php
namespace App\Service;

use App\Entity\Cms\Article as ArticleEntity;
use App\Entity\Cms\File as FileEntity;
use App\Entity\Cms\Image as ImageEntity;
use App\Entity\Cms\Tag as TagEntity;
use App\Entity\PhpBB\Topic as TopicEntity;
use App\Entity\PhpBB\Post as PostEntity;
use App\Service\Cms\Article as ArticleService;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\ArticleUrlGenerator;
use App\Service\Cms\File as FileService;
use App\Service\Cms\FileEditor;
use App\Service\Cms\FileUrlGenerator;
use App\Service\Cms\Image as ImageService;
use App\Service\Cms\ImageEditor;
use App\Service\Cms\ImageUrlGenerator;
use App\Service\Cms\Tag as TagService;
use App\Service\Cms\TagEditor;
use App\Service\Cms\TagUrlGenerator;
use App\Service\Sentinel\ArticleSentinel;
use App\Service\Sentinel\FileSentinel;
use App\ServiceCollection\Cms\ArticleAuthorCollection;
use App\Service\PhpBB\ForumUrlGenerator;
use App\ServiceCollection\Cms\TagCollection;
use App\ServiceCollection\PhpBB\TopicCollection;
use App\Service\PhpBB\Topic as TopicService;
use App\Service\PhpBB\Post as PostService;
use App\ServiceCollection\Cms\ArticleCollection;
use App\ServiceCollection\Cms\FileCollection;
use App\ServiceCollection\Cms\FileEditorCollection;
use App\ServiceCollection\Cms\ImageCollection;
use Doctrine\ORM\EntityManagerInterface;
use Meilisearch\Bundle\SearchManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Lock\LockFactory;
use TurboLabIt\BaseCommand\Service\ProjectDir;
use App\Entity\PhpBB\User as UserEntity;
use App\Service\User as UserService;
use App\ServiceCollection\UserCollection;
use App\Entity\Cms\Badge as BadgeEntity;
use App\Service\Cms\Badge as BadgeService;


class Factory
{
    protected ?ImageService $defaultSpotlight = null;
    protected ?TagService $defaultTag = null;
    protected User $currentUser;
    protected User $currentUserAsAuthor;


    //<editor-fold defaultstate="collapsed" desc="*** __construct ***">
    public function __construct(
        protected EntityManagerInterface $em, protected ProjectDir $projectDir, protected Security $security,
        protected SearchManagerInterface $searchService,

        protected StopWords $stopWords,
        protected UrlGeneratorInterface $urlGenerator,
        protected ArticleUrlGenerator $articleUrlGenerator,
        protected TagUrlGenerator $tagUrlGenerator,
        protected ImageUrlGenerator $imageUrlGenerator,
        protected FileUrlGenerator $fileUrlGenerator,
        protected ForumUrlGenerator $forumUrlGenerator,
        protected UserUrlGenerator $userUrlGenerator,
        protected LockFactory $lockFactory,
    ) {}
    //</editor-fold>


    public function getEntityManager() : EntityManagerInterface { return $this->em; }

    public function getProjectDir() : ProjectDir { return $this->projectDir; }

    public function getStopWords() : StopWords { return $this->stopWords; }

    public function getUrlGenerator() : UrlGeneratorInterface { return $this->urlGenerator; }

    public function getLockFactory() : LockFactory { return $this->lockFactory; }

    public function getCurrentUser() : ?UserService
    {
        if( !empty($this->currentUser) ) {
            return $this->currentUser;
        }

        $entity = $this->security->getUser();
        if( !($entity instanceof UserEntity) || empty($entity->getId()) ) {
            return null;
        }

        return $this->currentUser = $this->createUser($entity);
    }


    public function getCurrentUserAsAuthor() : ?UserService
    {
        /**
         * This method is needed to store a DB relation to the User entity (phpBB).
         *
         * if we use the getCurrentUser() output ==> $currentUser is unknown to Doctrine:
         *
         * A new entity was found through the relationship 'App\Entity\Cms\ArticleAuthor#user' that was not configured
         *   to cascade persist operations for entity: App\Entity\PhpBB\User@--
         */

        if( !empty($this->currentUserAsAuthor) ) {
            return $this->currentUserAsAuthor;
        }

        $currentUserId = $this->getCurrentUser()?->getId();

        if( empty($currentUserId) ) {
            return null;
        }

        return $this->currentUserAsAuthor = $this->createUser()->load($currentUserId);
    }


    public function getViews() : Views { return (new Views($this, $this->urlGenerator)); }

    protected function createTextProcessor() : TextProcessor
    {
        return new TextProcessor( new HtmlProcessorForStorage($this) );
    }


    //<editor-fold defaultstate="collapsed" desc="*** Article ***">
    public function createArticle(?ArticleEntity $entity = null) : ArticleService
    {
        $service = new ArticleService($this);
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function createArticleEditor(?ArticleEntity $entity = null) : ArticleEditor
    {
        $service = new ArticleEditor($this, $this->createTextProcessor());
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function getArticleUrlGenerator() : ArticleUrlGenerator { return $this->articleUrlGenerator; }

    public function createArticleCollection() : ArticleCollection { return new ArticleCollection($this, $this->searchService); }

    public function createArticleAuthorCollection(null|UserEntity|UserService $author) : ArticleAuthorCollection
    {
        $collection = new ArticleAuthorCollection($this);
        if( !empty($author) ) {
            $collection->setAuthor($author);
        }

        return $collection;
    }


    public function createArticleSentinel(?ArticleService $article = null) : ArticleSentinel
    {
        $service = new ArticleSentinel($this);

        if( !empty($article) ) {
            $service->setArticle($article);
        }

        return $service;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** Tag ***">
    public function createTag(?TagEntity $entity = null) : TagService
    {
        $service = new TagService($this);
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function createDefaultTag() : TagService
    {
        if( !empty($this->defaultTag) ) {
            return $this->defaultTag;
        }

        $entity =
            new TagEntity()
                ->setId(TagService::ID_DEFAULT_TAG)
                ->setTitle("PC");

        return $this->defaultTag = $this->createTag($entity);
    }


    public function createTagEditor(?TagEntity $entity = null) : TagEditor
    {
        $service = new TagEditor($this, $this->createTextProcessor());
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function getTagUrlGenerator() : TagUrlGenerator { return $this->tagUrlGenerator; }

    public function createTagCollection() : TagCollection { return new TagCollection($this); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** Image ***">
    public function createDefaultSpotlight() : ImageService
    {
        if( !empty($this->defaultSpotlight) ) {
            return $this->defaultSpotlight;
        }

        $entity =
            new ImageEntity()
                ->setId(ImageService::ID_DEFAULT_SPOTLIGHT)
                ->setFormat(ImageEntity::FORMAT_PNG)
                ->setWatermarkPosition(ImageEntity::WATERMARK_DISABLED)
                ->setTitle("T-TurboLab.it");

        $this->defaultSpotlight = $this->createImage($entity);
        return $this->defaultSpotlight;
    }


    public function createImage(?ImageEntity $entity = null) : ImageService
    {
        $service = new ImageService($this);
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function createImageEditor(?ImageEntity $entity = null) : ImageEditor
    {
        $service = new ImageEditor($this, $this->createTextProcessor());
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function getImageUrlGenerator() : ImageUrlGenerator { return $this->imageUrlGenerator; }


    public function createImageCollection() : ImageCollection { return new ImageCollection($this); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** File ***">
    public function createFile(?FileEntity $entity = null) : FileService
    {
        $service = new FileService($this);
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function createFileEditor(?FileEntity $entity = null) : FileEditor
    {
        $service = new FileEditor($this, $this->createTextProcessor());
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function createFileCollection() : FileCollection { return new FileCollection($this); }

    public function createFileEditorCollection() : FileEditorCollection { return new FileEditorCollection($this); }

    public function getFileUrlGenerator() : FileUrlGenerator { return $this->fileUrlGenerator; }


    public function createFileSentinel(?FileService $file = null) : FileSentinel
    {
        $service = new FileSentinel($this);

        if( !empty($file) ) {
            $service->setFile($file);
        }

        return $service;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** Badge ***">
    public function createBadge(?BadgeEntity $entity = null) : BadgeService
    {
        $service = new BadgeService($this);
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** Forum ***">
    public function getForumUrlGenerator() : ForumUrlGenerator { return $this->forumUrlGenerator; }

    public function createTopic(?TopicEntity $entity = null) : TopicService
    {
        $service = new TopicService($this);
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function createTopicCollection() : TopicCollection { return new TopicCollection($this); }


    public function createPost(?PostEntity $entity = null) : PostService
    {
        $service = new PostService($this);
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** User ***">
    public function createUser(?UserEntity $entity = null) : UserService
    {
        $service = new UserService($this);
        if( !empty($entity) ) {
            $service->setEntity($entity);
        }

        return $service;
    }


    public function createUserCollection() : UserCollection { return new UserCollection($this); }

    public function getUserUrlGenerator() : UserUrlGenerator { return $this->userUrlGenerator; }
    //</editor-fold>


    public function createService(string $cmsType, null|ArticleEntity|TagEntity|FileEntity $entity = null) : ArticleService|TagService|FileService
    {
        return
            match($cmsType) {
                ArticleEntity::class, ArticleEntity::TLI_CLASS  => $this->createArticle($entity),
                TagEntity::class, TagEntity::TLI_CLASS          => $this->createTag($entity),
                FileEntity::class, FileEntity::TLI_CLASS        => $this->createFile($entity),
                default => throw new ServiceNotFoundException($cmsType)
            };
    }
}
