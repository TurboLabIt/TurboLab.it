<?php
namespace App\Tests\Editor;

use App\Command\ChristmasArticleGeneratorCommand;
use App\Entity\Cms\Article as ArticleEntity;
use App\Entity\Cms\Badge as BadgeEntity;
use App\Entity\Cms\TagBadge;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\Badge;
use App\Service\Cms\Tag;
use App\Service\Newsletter;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
use Meilisearch\Bundle\SearchManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;


/**
 * What an Article service holds once it has loaded an article: the same as a fresh one, whatever it loaded before;
 * each badge once, whether the article or its tags carry it; every author and tag of the article that the newsletter
 * and the Christmas generator find again and update.
 *
 * The fixtures live in a transaction rolled back after each test, so no other process ever sees them: NewsletterSendTest's
 * newsletter run would otherwise take the newsletter fixture for the week's article on the web
 */
class ArticleLoadingTest extends BaseT
{
    use ClockSensitiveTrait;

    private const string FIXTURE_TITLE_SUFFIX = ' (tli-test-article-loading ';

    // every article a test built: the search index isn't in the transaction, and takes each one as it's saved
    private array $arrArticlesToUnindex = [];


    public function testAReusedServiceKeepsNothingOfTheArticleBefore() : void
    {
        // the quality test article has images in its text and the badges of its tags, the privacy policy one image
        $first  = static::getArticle();
        $second = static::getArticle(Article::ID_PRIVACY_POLICY);

        $this->assertNotSame(
            $this->describe($first)['imagesInUse'], $this->describe($second)['imagesInUse'],
            "Fixture: the two articles have the same images in use"
        );

        $this->assertNotSame(
            $this->describe($first)['badges'], $this->describe($second)['badges'], "Fixture: the two articles have the same badges"
        );

        // fills every cache with the first article, then loads the second in the same service
        $reused = static::getFactory()->createArticle()->load( $first->getId() );
        $this->describe($reused);
        $reused->load( $second->getId() );

        $this->assertSame( $this->describe($second), $this->describe($reused) );
    }


    public function testABadgeOfTheArticleAndOfItsTagsIsListedOnce() : void
    {
        $this->beginFixtures();

        $author = static::getUser();
        $badge  = static::getFactory()->createBadge()->load(Badge::ID_AI);

        // in review: the badges are shown only on a page its visitor can read
        $article =
            $this->buildArticle('Badge', [User::ID_TESTER], [])
                ->setPublishingStatus(PublishingStatus::READY_FOR_REVIEW)
                ->addBadge($badge, $author);

        foreach([Tag::ID_HARDWARE, Tag::ID_SECURITY] as $tagId) {

            $tag = static::getTag($tagId);
            $this->assertEmpty( $tag->getBadges(), "Fixture: the tag $tagId has badges of its own" );

            // the same badge on each tag of the article (no editor gives a tag a badge: it's done in the database)
            static::getEntityManager()->persist( new TagBadge()->setTag( $tag->getEntity() )->setBadge( $badge->getEntity() ) );
            $article->addTag($tag, $author);
        }

        $articleId = $article->save()->getId();
        static::getEntityManager()->clear();

        $article = static::getFactory()->createArticle()->load($articleId);

        $this->assertSame(
            [Badge::ID_AI], array_keys( $article->getBadges() ),
            "A badge that the article and its tags carry is listed once, under its ID"
        );

        // one box on the page, not one per tag with the same element IDs
        $html = static::getTwig()->render('article/badges.html.twig', ['Article' => $article]);
        $this->assertCount(1, new Crawler($html)->filter('.tli-badge'));
    }


    public function testTheNewsletterOnTheWebComesBackWithAllItsAuthorsAndTags() : void
    {
        // Newsletter::saveOnTheWeb() adds the System account and the newsletter tag to the article it finds again
        $this->assertAllItsAuthorsAndTags(
            Newsletter::TITLE, PublishingStatus::PUBLISHED, '2035-12-11 00:00', User::ID_SYSTEM, Tag::ID_NEWSLETTER_TLI,
            fn(ArticleEditor $article) => $article->loadExistingNewsletterOnTheWeb()
        );
    }


    public function testTheChristmasArticleComesBackWithAllItsAuthorsAndTags() : void
    {
        // ChristmasArticleGeneratorCommand adds the default admin and the TurboLab.it tag, whatever the article's status
        $this->assertAllItsAuthorsAndTags(
            ChristmasArticleGeneratorCommand::ARTICLE_TITLE, PublishingStatus::DRAFT, '2035-12-20 00:00',
            User::ID_DEFAULT_ADMIN, Tag::ID_TURBOLAB_IT,
            fn(ArticleEditor $article) => $article->loadExistingChristmas()
        );
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        // the ones a save reached: the rollback leaves the entity its ID
        $arrSaved = array_filter($this->arrArticlesToUnindex, fn(ArticleEntity $entity) => $entity->getId() !== null);
        if( !empty($arrSaved) ) {
            static::getService(SearchManagerInterface::class)->remove( array_values($arrSaved) );
        }

        $this->arrArticlesToUnindex = [];
        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    /** everything an Article service keeps once asked (the caches clear() must empty) */
    private function describe(Article $article) : array
    {
        return [
            'images'        => array_keys( $article->getImages() ),
            'imagesInUse'   => array_keys( $article->getImagesInUse() ),
            'tags'          => array_keys( $article->getTags() ),
            'authors'       => array_keys( $article->getAuthors() ),
            'files'         => array_keys( $article->getFiles() ),
            'badges'        => array_values( array_map(fn(BadgeEntity $badge) => $badge->getId(), $article->getBadges()) ),
            'spotlight'     => $article->getSpotlight()?->getId(),
            'commentsTopic' => $article->getCommentsTopic()?->getId(),
            'body'          => md5( $article->getBodyForDisplay() ),
            'previous'      => $article->getPreviousArticle()?->getId(),
            'next'          => $article->getNextArticle()?->getId(),
        ];
    }


    /**
     * The article is the year's (or the week's) only one at the clock of the test, 2035. What the caller adds again is
     * its second author and tag: a LIMIT on the rows of the query, which joins both, would leave them out
     */
    private function assertAllItsAuthorsAndTags(
        string $title, PublishingStatus $status, string $publishedAt, int $authorId, int $tagId, callable $fxLoad
    ) : void
    {
        static::mockTime( new DateTimeImmutable('2035-12-10 10:00') );
        $this->beginFixtures();

        $arrAuthorIds   = [User::ID_TESTER, $authorId];
        $arrTagIds      = [Tag::ID_WINDOWS, $tagId];

        $articleId =
            $this->buildArticle($title, $arrAuthorIds, $arrTagIds)
                ->setPublishingStatus($status)
                ->setPublishedAt( new DateTimeImmutable($publishedAt) )
                ->save()->getId();

        // as on a run of the command: the article isn't loaded yet
        static::getEntityManager()->clear();

        $article = $fxLoad( static::getFactory()->createArticleEditor() );

        $this->assertSame($articleId, $article->getId(), "The fixture isn't the article found");
        $this->assertEqualsCanonicalizing( $arrAuthorIds, array_keys( $article->getAuthors() ) );
        $this->assertEqualsCanonicalizing( $arrTagIds, array_keys( $article->getTags() ) );

        // what the caller does next: with the first row's author and tag alone, these went in again and hit the unique indexes
        $author = static::getUser($authorId);
        $article->addAuthor($author)->addTag( static::getTag($tagId), $author )->save();

        $connection = static::getEntityManager()->getConnection();

        $this->assertEqualsCanonicalizing(
            $arrAuthorIds,
            array_map(intval(...), $connection->fetchFirstColumn("SELECT user_id FROM article_author WHERE article_id = ?", [$articleId]))
        );

        $this->assertEqualsCanonicalizing(
            $arrTagIds,
            array_map(intval(...), $connection->fetchFirstColumn("SELECT tag_id FROM article_tag WHERE article_id = ?", [$articleId]))
        );
    }


    // the transaction tearDown() rolls back: the fixtures are seen by this connection only
    private function beginFixtures() : void { static::getEntityManager()->getConnection()->beginTransaction(); }


    private function buildArticle(string $title, array $arrAuthorIds, array $arrTagIds) : ArticleEditor
    {
        $article =
            static::getFactory()->createArticleEditor()
                ->setTitle( $title . uniqid(self::FIXTURE_TITLE_SUFFIX) . ')' )
                ->setFormat(ArticleFormat::ARTICLE);

        foreach($arrAuthorIds as $authorId) {
            $article->addAuthor( static::getUser($authorId) );
        }

        foreach($arrTagIds as $tagId) {
            $article->addTag( static::getTag($tagId), static::getUser() );
        }

        // before the save: the index takes it then, and the test may stop right after
        $this->arrArticlesToUnindex[] = $article->getEntity();
        return $article;
    }
    //</editor-fold>
}
