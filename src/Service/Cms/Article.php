<?php
namespace App\Service\Cms;

use App\Entity\Cms\Article as ArticleEntity;
use App\Entity\Cms\ArticleTag;
use App\Enum\ArticleFormat;
use App\Enum\ImageSize;
use App\Enum\PublishingStatus;
use App\Exception\ArticleNotFoundException;
use App\Repository\Cms\ArticleRepository;
use App\Service\Cms\Image as ImageService;
use App\Service\Cms\Tag as TagService;
use App\Service\Factory;
use App\Service\HtmlProcessorBase;
use App\Service\HtmlProcessorForDisplay;
use App\Service\PhpBB\Topic;
use App\Trait\AuthorableTrait;
use App\Trait\VisitableServiceTrait;
use DateTimeImmutable;
use IntlDateFormatter;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function Symfony\Component\Clock\now;


class Article extends BaseCmsService
{
    const string ENTITY_CLASS           = ArticleEntity::class;
    const string TLI_CLASS              = ArticleEntity::TLI_CLASS;
    const string NOT_FOUND_EXCEPTION    = ArticleNotFoundException::class;

    const int ID_FORUM_IMAGES                   = 24;       // 👀 https://turbolab.it/24
    const int ID_HOW_TO_JOIN                    = 28;       // 👀 https://turbolab.it/28
    const int ID_ABOUT_US                       = 40;       // 👀 https://turbolab.it/40
    const int ID_ISSUE_REPORT                   = 49;       // 👀 https://turbolab.it/49
    const int ID_FORUM_RULES                    = 161;      // 👀 https://turbolab.it/161
    const int ID_NEWSLETTER                     = 402;      // 👀 https://turbolab.it/402
    const int ID_PRIVACY_POLICY                 = 617;      // 👀 https://turbolab.it/617
    const int ID_COOKIE_POLICY                  = 681;      // 👀 https://turbolab.it/681
    const int ID_DONATIONS                      = 1126;     // 👀 https://turbolab.it/1126
    const int ID_BITTORRENT_GUIDE               = 669;      // 👀 https://turbolab.it/669
    const int ID_QUALITY_TEST                   = 1939;     // 👀 https://turbolab.it/1939
    const int ID_EMULE_GUIDE                    = 3020;     // 👀 https://turbolab.it/3020
    const int ID_REMOVED                        = 4064;     // 👀 https://turbolab.it/4064

    // writing/insert guides for authors
    const int ID_AUTHOR_GUIDE_SIGN_ARTICLES     = 2329;     // 👀 https://turbolab.it/2329
    const int ID_AUTHOR_GUIDE_POLICY_AI         = 4524;     // 👀 https://turbolab.it/4524
    const int ID_AUTHOR_GUIDE_SPOTLIGHT         = 4831;     // 👀 https://turbolab.it/4831
    const int ID_AUTHOR_GUIDE_NEWS_WRITE        = 26;       // 👀 https://turbolab.it/26
    const int ID_AUTHOR_GUIDE_NEWS_INSERT       = 222;      // 👀 https://turbolab.it/222
    const int ID_AUTHOR_GUIDE_ARTICLE_WRITE     = 46;       // 👀 https://turbolab.it/46
    const int ID_AUTHOR_GUIDE_ARTICLE_INSERT    = 3990;     // 👀 https://turbolab.it/3990

    // actions of the editor's menus, not values: they come in the same parameter as a status or a format, never stored
    const int PUBLISHING_ACTION_PUBLISH_URGENTLY    = 55;
    const int FORMAT_ACTION_SPONSOR                 = 22;


    use AuthorableTrait, VisitableServiceTrait;

    //<editor-fold defaultstate="collapsed" desc="*** 🍹 Class properties ***">
    #[\Override]
    protected ArticleEntity $entity;
    protected ?array $arrImages             = null;
    protected ?array $arrImagesInUse        = null;
    protected ?array $arrTags               = null;
    protected ?array $arrFiles              = null;
    protected ?ImageService $spotlight      = null;
    protected HtmlProcessorForDisplay $htmlProcessor;
    protected ?Topic $commentsTopic         = null;
    protected ?string $articleBodyForDisplay = null;
    protected array $arrPrevNextArticles    = [];
    protected ?array $arrBadges             = null;
    //</editor-fold>

    public function __construct(protected Factory $factory) { $this->clear(); }


    #[\Override]
    public function clear() : static
    {
        parent::clear();

        $this->htmlProcessor = new HtmlProcessorForDisplay($this->factory);

        foreach([
                'arrTags', 'arrAuthors', 'arrFiles', 'arrBadges',
                'spotlight', 'commentsTopic', 'articleBodyForDisplay', 'arrImages', 'arrImagesInUse'
            ] as $property) {
            $this->$property = null;
        }

        $this->arrPrevNextArticles = [];

        return $this;
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🗄️ Database ORM entity ***">
    #[\Override]
    public function getRepository() : ArticleRepository
    {
        return $this->factory->getEntityManager()->getRepository(ArticleEntity::class);
    }

    public function setEntity(?ArticleEntity $entity = null) : static
    {
        $this->localViewCount   = $entity?->getViews() ?? 0;
        $this->entity           = $entity ?? new (static::ENTITY_CLASS)();

        return $this;
    }

    public function getEntity() : ?ArticleEntity { return $this->entity ?? null; }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 👮🏻 Special access ***">
    public function isListable() : bool { return $this->factory->createArticleSentinel($this)->canList(); }

    public function isReadable() : bool { return $this->factory->createArticleSentinel($this)->canView(); }

    public function isEditable() : bool { return $this->factory->createArticleSentinel($this)->canEdit(); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🗞️ Publishing ***">
    public function isVisitable() : bool { return in_array($this->getPublishingStatus(), PublishingStatus::VISIBLE, true); }

    public function getPublishingStatus() : PublishingStatus { return $this->entity->getPublishingStatus(); }

    public function isDraft() : bool { return $this->entity->getPublishingStatus() === PublishingStatus::DRAFT; }

    public function isInReview() : bool { return $this->entity->getPublishingStatus() === PublishingStatus::READY_FOR_REVIEW; }

    public function isPublished() : bool
    {
        return $this->entity->getPublishingStatus() === PublishingStatus::PUBLISHED && !empty( $this->getPublishedAt() );
    }

    /**
     * Published with a date still ahead: the article is live and indexable already, the date only staggers the
     * homepage and social. Who can't edit the article sees that date in the calendar only, and the structured data
     * leave it out
     */
    public function isUpcoming() : bool { return $this->isPublished() && $this->getPublishedAt() > now(); }

    public function isKo() : bool { return $this->entity->getPublishingStatus() === PublishingStatus::KO; }

    public function getPublishedAt() : ?DateTimeImmutable { return $this->entity->getPublishedAt(); }

    public function getPublishedAtRecencyLabel() : ?string
    {
        if( !$this->isPublished() ) {
            return null;
        }

        $diff = $this->getPublishedAt()->getTimestamp() - now()->getTimestamp();

        // upcoming, less than 24 ours)
        if( $diff > 0 && $diff <= 24 * 60 * 60 ) {
            return 'Uscirà FRA POCO!';
        }

        // upcoming, 3 days
        if( $diff > 0 && $diff <= 72 * 60 * 60 ) {
            return 'Uscirà fra pochi giorni';
        }

        // upcoming
        if( $diff > 0 ) {
            return 'Uscirà prossimamente';
        }

        // past, earlier today
        if( $diff > -24 * 60 * 60 ) {
            return 'Uscito OGGI!';
        }

        // past, recent
        if( abs($diff) <= 72 * 60 * 60 ) {
            return 'Uscito di recente';
        }

        return null;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🗞️ Format ***">
    public function isNews() : bool { return $this->entity->getFormat() === ArticleFormat::NEWS; }

    public function getFormat() : ?ArticleFormat { return $this->entity->getFormat(); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🐦‍🔥 Special features ***">
    public function isAllowExtendedHtml() : bool { return $this->entity->isAllowExtendedHtml(); }

    public function showAds() : bool { return $this->entity->showAds(); }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🖼️ Images ***">
    public function getImages() : array
    {
        if( !is_array($this->arrImages) ) {

            $this->arrImages = [];

            foreach($this->entity->getImages() as $junction) {

                $junctionRanking    = $junction->getRanking();
                $imageEntity        = $junction->getImage();
                $imageId            = $imageEntity->getId();

                $this->arrImages[$imageId] =
                    $this->factory->createImage($imageEntity)
                        ->setTempOrder($junctionRanking);
            }

            uasort($this->arrImages, fn(Image $img1, Image $img2) => $img1->getTempOrder() <=> $img2->getTempOrder());
        }

        return $this->arrImages;
    }


    public function getImagesInUse() : array
    {
        if( is_array($this->arrImagesInUse) ) {
            return $this->arrImagesInUse;
        }

        $this->arrImagesInUse = [];

        $body = $this->getBody();

        if( empty($body) ) {
            return [];
        }

        $arrImagesIds = [];
        preg_match_all(HtmlProcessorForDisplay::REGEX_IMAGE_PLACEHOLDER, $body, $arrImagesIds);

        if( empty($arrImagesIds[0]) ) {
            return [];
        }

        $arrAllAttachedImages = $this->getImages();

        foreach($arrImagesIds[0] as $id) {

            if( array_key_exists($id, $arrAllAttachedImages) ) {

                $key = (string)$id;
                $this->arrImagesInUse[$key] = $arrAllAttachedImages[$key];
            }
        }

        return $this->arrImagesInUse;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** ☀️ Spotlight ***">
    public function getSpotlightOrDefaultUrl(ImageSize $size) : string
    {
        return $this->getSpotlightOrDefault()->getUrl($size);
    }

    public function getSpotlightOrDefaultMetaUrl(ImageSize $size) : string
    {
        return $this->getSpotlightOrDefault()->getMetaUrl($size);
    }

    public function getSpotlightUrl(ImageSize $size) : ?string { return $this->getSpotlight()?->getUrl($size); }

    public function getSpotlight() : ?ImageService
    {
        if( !$this->isListable() ) {
            return null;
        }

        if( !empty($this->spotlight) ) {
            return $this->spotlight;
        }

        $spotlightEntity = $this->entity->getSpotlight();
        if( empty($spotlightEntity) ) {
            return null;
        }

        $this->spotlight = $this->factory->createImage($spotlightEntity);
        return $this->spotlight;
    }


    public function getSpotlightOrDefault() : ImageService
    {
        $spotlight = $this->getSpotlight();
        if( !empty($spotlight) ) {
            return $spotlight;
        }

        return $this->spotlight = $this->factory->createDefaultSpotlight();
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🏷️ Tags ***">
    public function getTags() : array
    {
        if( is_array($this->arrTags) ) {
            return $this->arrTags;
        }

        $this->arrTags = [];
        $tagJunctionEntities = $this->entity->getTags()->getValues();

        usort($tagJunctionEntities, fn(ArticleTag $junction1, ArticleTag $junction2) =>
            $junction2->getTag()->getRanking() <=> $junction1->getTag()->getRanking() ?:
                $junction2->getRanking() <=> $junction1->getRanking()
        );

        foreach($tagJunctionEntities as $junctionEntity) {

            $tagEntity              = $junctionEntity->getTag();
            $tagId                  = (string)$tagEntity->getId();
            $this->arrTags[$tagId]  = $this->factory->createTag($tagEntity);
        }

        return $this->arrTags;
    }


    public function getTopTag() : ?TagService
    {
        return array_first( $this->getTags() );
    }


    public function getTopTagOrDefault() : TagService
    {
        return $this->getTopTag() ?? $this->factory->createDefaultTag();
    }


    public function hasTag(Tag $tag) : bool { return array_key_exists($tag->getId(), $this->getTags()); }

    public function isSponsored() : bool { return array_key_exists(Tag::ID_SPONSOR, $this->getTags()); }

    // by its title, not by the newsletter's tag: the guide to subscribing (ID_NEWSLETTER) carries that one too
    public function isNewsletter() : bool { return $this->entity->isNewsletter(); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 📂 Files ***">
    public function getFiles() : array
    {
        if( is_array($this->arrFiles) ) {
            return $this->arrFiles;
        }

        $this->arrFiles = [];

        $fileJunctionEntities = $this->entity->getFiles();
        foreach($fileJunctionEntities as $junctionEntity) {

            $fileEntity = $junctionEntity->getFile();
            $fileId     = $fileEntity->getId();
            $this->arrFiles[$fileId] = $this->factory->createFile($fileEntity);
        }

        return $this->arrFiles;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 💬 Comments ***">
    public function getCommentsTopic() : ?Topic
    {
        if( !empty($this->commentsTopic) ) {
            return $this->commentsTopic;
        }

        $entity = $this->entity->getCommentsTopic();
        if( empty($entity) ) {
            return null;
        }

        return $this->commentsTopic = $this->factory->createTopic($entity);
    }


    public function getCommentsNum(bool $formatted = true) : null|int|string
    {
        $topic = $this->getCommentsTopic();
        if( empty($topic) ) {
            return null;
        }

        $num = $topic->getPostNum();
        $num = empty($num) ? 0 : ($num - 1);

        if($formatted && !empty($num) ) {
            $num = number_format($num, 0, '', '.');
        }

        return $num;
    }


    public function getCommentsUrl() : ?string { return $this->getCommentsTopic()?->getUrl(); }


    public function getAddNewCommentUrl() : string { return $this->getCommentsTopic()?->getReplyUrl(); }


    public function getCommentsAjaxLoadingUrl() : ?string
    {
        if( $this->getCommentsNum() == 0 ) {
            return null;
        }

        return $this->getCommentsTopic()?->getCommentsAjaxLoadingUrl();
    }


    /**
     * The comments topic is approved when it's created, and its first post shows the article under the name of
     * its author. Before publication, it would let a new user skip the approval phpBB requires for their first
     * posts (https://github.com/TurboLabIt/TurboLab.it/issues/126): an article in review gets it only if
     * every author is trusted (User::isTrustedAuthor()), all the others when an editor publishes them
     */
    public function isCommentsTopicAllowed() : bool
    {
        if( $this->isPublished() ) {
            return true;
        }

        if( !$this->isVisitable() ) {
            return false;
        }

        $authors = $this->getAuthors();
        if( empty($authors) ) {
            return false;
        }

        return array_all($authors, fn($author) => $author->isTrustedAuthor());
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🔄 Prev/Next articles ***">
    public function getPreviousArticle() : ?self { return $this->loadPrevNextArticle("prev"); }

    public function getNextArticle() : ?self { return $this->loadPrevNextArticle("next"); }

    protected function loadPrevNextArticle(string $index) : ?self
    {
        if( !$this->isPublished() ) {
            return null;
        }

        if( !empty($this->arrPrevNextArticles) ) {
            return $this->arrPrevNextArticles[$index] ?? null;
        }

        $collArticles = $this->factory->createArticleCollection()->loadPrevNextArticle($this);

        foreach($collArticles as $article) {

            $which = $article->getPublishedAt()->format('U') < $this->getPublishedAt()->format('U')  ? 'prev' : 'next';
            $this->arrPrevNextArticles[$which] = $article;
        }

        return $this->arrPrevNextArticles[$index] ?? null;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🛋️ Text ***">
    #[\Override]
    public function getTitle() : ?string
    {
        if( $this->isListable() ) {
            return parent::getTitle();
        }

        return 'Articolo non disponibile';
    }


    public function getTitleWithFreshUpdatedAt() : ?string
    {
        $title = $this->getTitle();

        if( !$this->isListable() ) {
            return $title;
        }

        $updatedAt  = $this->getUpdatedAt();
        $dateLimit  = now('-2 months');

        if( !$this->isPublished() || $updatedAt < $dateLimit) {
            return $title;
        }

        $txtUpdatedAt =
            new IntlDateFormatter(
                'it_IT', IntlDateFormatter::NONE, IntlDateFormatter::NONE, null, IntlDateFormatter::GREGORIAN,
                /**
                 * news     : 28 agosto 2024, ore 22:37
                 * article  : agosto 2024
                 */
                $this->isNews() ? "d MMMM yyyy, 'ore' HH:mm" : 'MMMM yyyy'

            )->format($updatedAt);

        return "$title (aggiornato: $txtUpdatedAt)";
    }


    // the first paragraph: who can't read the text doesn't get its beginning either
    public function getAbstract() : ?string
    {
        if( !$this->isReadable() ) {
            return null;
        }

        // this returns: <p>Per mostrare un "messaggio" in \'JS\', si usa: <tt>&lt;script&gt;alert(&quot;bòòm&quot;);&lt;/script&gt;</tt></p>
        $text = (string)$this->entity->getAbstract();

        $text = trim( strip_tags($text) );
        return HtmlProcessorBase::decode($text);
    }


    public function getBody() : ?string
    {
        if( $this->isListable() ) {
            return $this->entity->getBody();
        }

        return null;
    }


    /**
     * A fingerprint of the stored title and body, what a save from the editor overwrites: the page keeps the one it was
     * built from, to notice an edit made elsewhere. Not updated_at: an edit straight in the database can leave it as it
     * is, and the comments topic's sync moves it after a save. From the entity: getTitle() and getBody() mask the text
     * of an article the viewer can't list
     */
    public function getContentRevision() : string
    {
        return hash('xxh128', $this->entity->getTitle() . "\0" . $this->entity->getBody());
    }


    public function getBodyForDisplay() : string
    {
        if( is_string($this->articleBodyForDisplay) ) {
            return $this->articleBodyForDisplay;
        }

        return $this->articleBodyForDisplay = $this->htmlProcessor->processArticleBody($this);
    }

    /** Not for the editor, which would take the windows of the terminals for text, nor for the feed, which has no styles */
    public function getBodyForReading() : string { return $this->htmlProcessor->renderTerminals( $this->getBodyForDisplay() ); }

    public function textLengthIndex() : int
    {
        $articleBody = $this->getBodyForDisplay();

        $lengthIndex    = mb_strlen($articleBody) / 90;
        $imgCount       = mb_substr_count($articleBody, '<img');
        $aHrefCount     = mb_substr_count($articleBody, '<a');

        $lengthIndex    += $imgCount * 10;
        $lengthIndex    -= $aHrefCount * 0.5;

        return (int)$lengthIndex;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🕸️ URL ***">
    public function getUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        return $this->factory->getArticleUrlGenerator()->generateUrl($this, $urlType);
    }

    public function getShortUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        return $this->factory->getArticleUrlGenerator()->generateShortUrl($this, $urlType);
    }

    public function checkRealUrl(string $tagSlugDashId, string $articleSlugDashId) : ?string
    {
        $candidateUrl   = '/' . $tagSlugDashId . '/' . $articleSlugDashId;
        $realUrl        = $this->factory->getArticleUrlGenerator()->generateUrl($this, UrlGeneratorInterface::ABSOLUTE_PATH);
        return $candidateUrl === $realUrl ? null : $this->getUrl();
    }

    public function getSlug() : ?string { return $this->factory->getArticleUrlGenerator()->buildSlug($this); }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 📛 Badges ***">
    public function getBadges() : array
    {
        if( is_array($this->arrBadges) ) {
            return $this->arrBadges;
        }

        $this->arrBadges = [];
        foreach($this->entity->getBadges() as $junction) {

            $badge  = $junction->getBadge();
            $badgeId= (string)$badge->getId();
            $this->arrBadges[$badgeId] = $badge;
        }


        $tags = $this->getTags();

        foreach($tags as $tag) {

            if( !$tag instanceof Tag ) {
                continue;
            }

            // both lists are keyed by the badge ID: array_merge() would renumber them and list twice a badge that the
            // article and one of its tags (or two of its tags) carry, while + keeps the first and adds only new ones
            $this->arrBadges += $tag->getBadges();
        }

        return $this->arrBadges;
    }


    // the article's own link to the AI badge, which the editor's "Uso AI" menu sets and removes: not getBadges(), which
    // also lists its tags' badges, and the menu couldn't take one of those away
    public function hasAiBadge() : bool
    {
        foreach($this->entity->getBadges() as $junction) {

            if( $junction->getBadge()?->getId() === Badge::ID_AI ) {
                return true;
            }
        }

        return false;
    }
    //</editor-fold>


    public function getFeedGuId() : string
    {
        return
            implode(',', array_filter([
                $this->entity->getId(),  $this->entity->getPublishingStatus()->value,
                $this->getPublishedAt()?->format('Y-m-d-H:i:s')
            ]));
    }


    public function getActiveMenu() : ?string
    {
        if( $this->isKo() ) {
            return null;
        }

        $topTagActiveMenu = $this->getTopTag()?->getActiveMenu();
        if( $topTagActiveMenu != 'guide' ) {
            return $topTagActiveMenu;
        }

        if( $this->isNews() ) {
            return 'news';
        }

        return 'guide';
    }


    public function getMetaRobots() : string
    {
        if( !$this->isPublished() ) {
            return 'noindex,nofollow';
        }

        // the week's titles and first paragraphs, all from pages of their own: nothing to find in it
        return $this->isNewsletter() ? 'noindex,follow' : 'index,follow,max-image-preview:large';
    }


    /**
     * The most recent between "published" and "updated", never a date still ahead: an article scheduled days ahead was
     * last edited before it went out, and a dateModified older than datePublished makes no sense; until its date, the
     * last edit is all there is.
     */
    public function getModifiedAt() : ?DateTimeImmutable
    {
        $publishedAt    = $this->getPublishedAt();
        $updatedAt      = $this->getUpdatedAt();

        return empty($publishedAt) || $publishedAt > now() || $updatedAt > $publishedAt ? $updatedAt : $publishedAt;
    }


    /**
     * schema.org data for search engines: what Google reads to show an article in Top Stories,
     * Google News and Discover.
     */
    public function getStructuredData() : ?array
    {
        $publishedAt = $this->getPublishedAt();
        if( !$this->isPublished() || !$this->isListable() ) {
            return null;
        }

        $urlGenerator   = $this->factory->getUrlGenerator();
        $siteUrl        = $urlGenerator->generate('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $arrPublisher   = [
            "@type" => "Organization",
            "name"  => "TurboLab.it",
            "url"   => $siteUrl,
            "logo"  => [
                "@type" => "ImageObject",
                "url"   => $siteUrl . "images/logo/turbolab.it.png"
            ]
        ];

        $arrAuthors = [];
        foreach($this->getAuthorsNotSystem() as $author) {
            $arrAuthors[] = [
                "@type" => "Person",
                "name"  => $author->getUsername(),
                "url"   => $author->getUrl()
            ];
        }

        $arrData = [
            "@context"          => "https://schema.org",
            "@type"             => $this->isNews() ? "NewsArticle" : "Article",
            "mainEntityOfPage"  => ["@type" => "WebPage", "@id" => $this->getUrl()],
            "headline"          => (string)$this->getTitle(),
            "description"       => (string)$this->getAbstract(),
            "image"             => [ $this->getSpotlightOrDefaultMetaUrl(ImageSize::MAX) ],
            "datePublished"     => $publishedAt->format(DATE_ATOM),
            "dateModified"      => $this->getModifiedAt()->format(DATE_ATOM),
            "inLanguage"        => "it-IT",
            "articleSection"    => (string)$this->getTopTagOrDefault()->getNavTitle(),
            // an article signed by the System user alone is a staff piece: the site is its author
            "author"            => $arrAuthors ?: [$arrPublisher],
            "publisher"         => $arrPublisher
        ];

        // a date still ahead stays out: Google wants no future date, and the article is live already (isUpcoming())
        if( $this->isUpcoming() ) {
            unset($arrData["datePublished"]);
        }

        return $arrData;
    }


    /** Safe to print inside a <script> element as it is: <, >, &, ' and " are emitted as \uXXXX */
    public function getStructuredDataJson() : ?string
    {
        $arrData = $this->getStructuredData();
        if( empty($arrData) ) {
            return null;
        }

        return json_encode(
            $arrData,
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT |
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }
}
