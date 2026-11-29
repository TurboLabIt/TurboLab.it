<?php
namespace App\Service;

use App\Entity\Cms\Article;
use App\Entity\PhpBB\User as UserEntity;
use App\Exception\UserNotFoundException;
use App\Repository\PhpBB\UserRepository;
use App\ServiceCollection\Cms\BaseArticleCollection;
use DateTimeImmutable;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


class User extends BaseServiceEntity
{
    const string ENTITY_CLASS           = UserEntity::class;
    const string TLI_CLASS              = UserEntity::TLI_CLASS;
    const string NOT_FOUND_EXCEPTION    = UserNotFoundException::class;

    const int ID_DEFAULT_ADMIN  = UserEntity::ID_DEFAULT_ADMIN;

    // 👀 https://turbolab.it/forum/memberlist.php?mode=viewprofile&u=5103
    const int ID_SYSTEM = 5103;

    // 👀 https://turbolab.it/forum/memberlist.php?mode=viewprofile&u=4015
    const int ID_TESTER = 4015;

    // see isTrustedAuthor()
    const int TRUSTED_AUTHOR_MIN_ARTICLES   = 2;
    const int TRUSTED_AUTHOR_MONTHS         = 6;

    #[\Override]
    protected ?UserEntity $entity           = null;
    protected ?array $arrAdditionalFields   = null;
    protected ?int $articlesNum             = null;
    protected ?int $articlesPublishedNum    = null;
    protected array $arrArticlesCollections = [];


    public function __construct(protected Factory $factory) { $this->clear(); }

    //<editor-fold defaultstate="collapsed" desc="*** 🗄️ Database ORM entity ***">
    #[\Override]
    public function getRepository() : UserRepository
    {
        return $this->factory->getEntityManager()->getRepository(UserEntity::class);
    }

    public function setEntity(?UserEntity $entity = null) : static
    {
        $this->entity = $entity ?? new (static::ENTITY_CLASS)();
        return $this;
    }

    public function getEntity() : ?UserEntity { return $this->entity ?? null; }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🗄️ Load methods ***">
    public function loadByUsernameClean(string $usernameClean) : static
    {
        $this->clear();

        $entity = $this->getRepository()->getByUsernameClean($usernameClean);

        if( empty($entity) ) {

            $exceptionClass = static::NOT_FOUND_EXCEPTION;
            throw new $exceptionClass($usernameClean);
        }

        return $this->setEntity($entity);
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 👔 User name ***">
    public function getUsername() : string
    {
        // this returns: TLITester&lt;img src=x onerror=alert(document.domain)&gt;
        $username = $this->entity->getUsername();
        return HtmlProcessorBase::decode($username);
    }


    public function getUsernameClean() : string { return $this->entity->getUsernameClean(); }


    public function getFullName() : string
    {
        $usernameDecoded = $this->getUsername();

        $personName = $this->loadAdditionalFields()['pf_tli_fullname'] ?? null;

        if( empty($personName) ) {
            return $usernameDecoded;
        }

        $personNameDecoded = HtmlProcessorBase::decode($personName);

        return "$usernameDecoded ($personNameDecoded)";
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🪪 User data ***">
    public function isSystem() : bool { return $this->getId() == static::ID_SYSTEM; }

    public function getEmail() : string { return $this->entity->getEmail(); }

    public function getAvatarUrl() : ?string
    {
        if( $this->entity->getAvatarType() == 'avatar.driver.gravatar' ) {

            $gravatarEmail  = $this->entity->getAvatarFile() ?? $this->getEmail();
            $gravatarEmail  = mb_strtolower(trim($gravatarEmail));
            $hash           = hash('sha256', $gravatarEmail);

            return "https://gravatar.com/avatar/$hash?s=128&r=pg&d=identicon";
        }

        $avatarFile = $this->entity->getAvatarFile();
        if( !empty($avatarFile) ) {
            return "/forum/download/file.php?avatar=$avatarFile";
        }

        return null;
    }

    protected function loadAdditionalFields() : array
    {
        if( is_array($this->arrAdditionalFields) ) {
            return $this->arrAdditionalFields;
        }

        return $this->arrAdditionalFields = $this->getRepository()->getAdditionalFields( $this->getEntity() );
    }

    public function getBio() : ?string
    {
        $bio = $this->loadAdditionalFields()['pf_tli_bio'] ?? null;
        if( empty($bio) ) {
            return null;
        }

        $bioDecoded = HtmlProcessorBase::decode($bio);

        $bio = str_ireplace(['turbolab'], ['TurboLab.it'], $bioDecoded);
        return str_ireplace(['turbolab.it.it'], ['TurboLab.it'], $bio);
    }

    public function getPostNum() : ?int { return $this->entity->getPostNum(); }

    public function getRegistrationDate() : DateTimeImmutable { return $this->entity->getRegistrationDate(); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 👟 Object cache (stored on the entity) ***">
    public function setCachedData(string $cacheKey, mixed $data) : static
    {
        $this->entity->setCachedData($cacheKey, $data);
        return $this;
    }

    public function isCachedData(string $cacheKey) : bool { return $this->entity->isCachedData($cacheKey); }

    public function getCachedData(string $cacheKey) : mixed { return $this->entity->getCachedData($cacheKey); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 👮 Roles ***">
    public function isEditor() : bool { return $this->entity->isEditor(); }

    public function isAdmin() : bool { return $this->entity->isAdmin(); }


    /**
     * Staff, or TRUSTED_AUTHOR_MIN_ARTICLES articles already published in the last TRUSTED_AUTHOR_MONTHS months.
     * Their articles get the comments topic on the forum before an editor publishes them:
     * see Article::isCommentsTopicAllowed()
     */
    public function isTrustedAuthor() : bool
    {
        // the groups come with the login: an author loaded from an article has none, so isEditor() would say no
        $this->entity->setGroups( $this->getRepository()->getGroupNames( $this->getId() ) );

        if( $this->isEditor() ) {
            return true;
        }

        $recentlyPublishedNum =
            $this->factory->createArticleAuthorCollection($this)
                ->countRecentlyPublished(static::TRUSTED_AUTHOR_MONTHS);

        return $recentlyPublishedNum >= static::TRUSTED_AUTHOR_MIN_ARTICLES;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** ✏ Articles ***">
    public function getArticlesNum(bool $formatted = true) : int|string
    {
        $this->articlesNum ??= $this->factory->createArticleAuthorCollection($this)->countByArticleStatus();

        if( !$formatted ) {
            return $this->articlesNum;
        }

        return number_format($this->articlesNum, 0, null, ".");
    }


    public function getArticlesPublishedNum(bool $formatted = true) : int|string
    {
        $this->articlesPublishedNum ??=
            $this->factory->createArticleAuthorCollection($this)
                ->countByArticleStatus(Article::PUBLISHING_STATUS_PUBLISHED);

        if( !$formatted ) {
            return $this->articlesPublishedNum;
        }

        return number_format($this->articlesPublishedNum, 0, null, ".");
    }


    public function getArticlesDraft() : BaseArticleCollection
    {
        if( array_key_exists(Article::PUBLISHING_STATUS_DRAFT, $this->arrArticlesCollections) ) {
            return $this->arrArticlesCollections[Article::PUBLISHING_STATUS_DRAFT];
        }

        return
            $this->arrArticlesCollections[Article::PUBLISHING_STATUS_DRAFT] =
                $this->factory->createArticleAuthorCollection($this)->loadDrafts();
    }


    public function getArticlesInReview() : BaseArticleCollection
    {
        if( array_key_exists(Article::PUBLISHING_STATUS_READY_FOR_REVIEW, $this->arrArticlesCollections) ) {
            return $this->arrArticlesCollections[Article::PUBLISHING_STATUS_READY_FOR_REVIEW];
        }

        return
            $this->arrArticlesCollections[Article::PUBLISHING_STATUS_READY_FOR_REVIEW] =
                $this->factory->createArticleAuthorCollection($this)->loadInReview();
    }


    public function getArticlesPublished(?int $page = 1) : BaseArticleCollection
    {
        if( array_key_exists(Article::PUBLISHING_STATUS_PUBLISHED, $this->arrArticlesCollections) ) {
            return $this->arrArticlesCollections[Article::PUBLISHING_STATUS_PUBLISHED];
        }

        return
            $this->arrArticlesCollections[Article::PUBLISHING_STATUS_PUBLISHED] =
                $this->factory->createArticleAuthorCollection($this)->loadPublished($page);
    }


    // every publishing status, drafts and KO included. Reserve it to editors (see AuthorContoller)
    public function getArticles(?int $page = 1) : BaseArticleCollection
    {
        if( array_key_exists('all', $this->arrArticlesCollections) ) {
            return $this->arrArticlesCollections['all'];
        }

        return
            $this->arrArticlesCollections['all'] =
                $this->factory->createArticleAuthorCollection($this)->loadAll($page);
    }


    public function getArticlesLatestPublished() : BaseArticleCollection
    {
        if( array_key_exists('latest-published', $this->arrArticlesCollections) ) {
            return $this->arrArticlesCollections['latest-published'];
        }

        return
            $this->arrArticlesCollections['latest-published'] =
                $this->factory->createArticleAuthorCollection($this)->loadLatestPublished();
    }


    public function getArticlesKo() : BaseArticleCollection
    {
        if( array_key_exists('ko', $this->arrArticlesCollections) ) {
            return $this->arrArticlesCollections['ko'];
        }

        return
            $this->arrArticlesCollections['ko'] =
                $this->factory->createArticleAuthorCollection($this)->loadKo();
    }


    public function getArticlesOfTheYearNum() : int { return $this->entity->getArticlesOfTheYearNum(); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 📩 Newsletter ***">
    public function isSubscribedToNewsletter() : bool { return $this->entity->getAllowMassEmail(); }

    public function subscribeToNewsletter() : static
    {
        $this->entity->setAllowMassEmail(true);
        return $this;
    }


    public function unsubscribeFromNewsletter() : static
    {
        $this->entity->setAllowMassEmail(false);
        return $this;
    }


    public function getNewsletterUnsubscribeUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
        { return $this->factory->getUserUrlGenerator()->generateNewsletterUnsubscribeUrl($this, $urlType); }

    public function getNewsletterSubscribeUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
        { return $this->factory->getUserUrlGenerator()->generateNewsletterSubscribeUrl($this, $urlType); }


    public function getNewsletterOpenerUrl(
        ?string $redirectToUrl = null, bool $requiresUrlEncode = true, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL
    ) : string
    {
        return $this->factory->getUserUrlGenerator()->generateNewsletterOpenerUrl($this, $redirectToUrl, $requiresUrlEncode, $urlType);
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🕸️ URL ***">
    public function getUrl(?int $page = null, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
        { return $this->factory->getUserUrlGenerator()->generateUrl($this, $page, $urlType); }

    public function getForumUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
        { return $this->factory->getUserUrlGenerator()->generateForumProfileUrl($this, $urlType); }
    //</editor-fold>
}
