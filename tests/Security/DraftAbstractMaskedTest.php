<?php
namespace App\Tests\Security;

use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use App\Service\User;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;


/**
 * 🔒 REGRESSION GUARD — docs/security-audit.md finding #51 (RESOLVED 2027-01-01).
 *
 * A draft's title and authors are public, its text isn't, first paragraph (the abstract) included: its page gives it to
 * who can edit the draft only, /viste/bozze to nobody, as one cached copy serves everyone. From "ready" on, everybody
 * gets it.
 *
 * The article is made in a transaction rolled back after each test, in the connection of the kernel that answers the
 * requests too: no other process sees it
 */
class DraftAbstractMaskedTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX   = 'tli-test-draft-abstract-';
    private const string ABSTRACT               = 'zzprimo paragrafo di prova';

    private ?Article $article = null;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        // the client of the test before has a kernel, and a connection, of its own
        static::ensureKernelShutdown();
        static::$client = null;
    }


    #[TestWith(['visitor', false])]
    #[TestWith(['member', false])]
    #[TestWith(['author', true])]
    #[TestWith(['editor', true])]
    public function testTheDraftsPageGivesItToWhoCanEditOnly(string $reader, bool $getsIt) : void
    {
        $this->createArticle(PublishingStatus::DRAFT);

        $page = $this->openAs($reader, $this->article->getUrl());
        $this->assertStringContainsString($this->article->getTitle(), $page->html());

        $this->assertSame($getsIt, str_contains($page->html(), self::ABSTRACT), "Anywhere in the page, for $reader");

        foreach(['name="description"', 'property="og:description"', 'name="twitter:description"'] as $attribute) {
            $this->assertSame($getsIt ? self::ABSTRACT : '', $page->filter("meta[$attribute]")->attr('content'), $attribute);
        }
    }


    #[TestWith(['visitor'])]
    #[TestWith(['author'])]
    #[TestWith(['editor'])]
    public function testTheListOfTheDraftsGivesItToNobody(string $reader) : void
    {
        $this->createArticle(PublishingStatus::DRAFT);

        $page = $this->openAs($reader, '/viste/bozze');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($this->article->getTitle(), $page->html());
        $this->assertStringNotContainsString(self::ABSTRACT, $page->html());
        $this->assertSame('noindex,nofollow', trim( (string)$page->filter('meta[name="robots"]')->attr('content') ));
    }


    /** the search, the feeds, the editor's windows: whatever prints an article asks the service */
    public function testTheServiceGivesItToWhoCanEditOnly() : void
    {
        $this->createArticle(PublishingStatus::DRAFT);
        $this->assertNull( $this->article->getAbstract() );

        $this->article->getEntity()->setPublishingStatus(PublishingStatus::READY_FOR_REVIEW);
        $this->assertSame(self::ABSTRACT, $this->article->getAbstract());
    }


    public function testEverybodyGetsItOnceReady() : void
    {
        $this->createArticle(PublishingStatus::READY_FOR_REVIEW);

        $page = $this->openAs('visitor', $this->article->getUrl());
        $this->assertSame(self::ABSTRACT, $page->filter('meta[name="description"]')->attr('content'));

        $page = $this->openAs('visitor', '/viste/finiti');
        $this->assertStringContainsString($this->article->getTitle(), $page->html());
        $this->assertStringContainsString(self::ABSTRACT, $page->html());
    }


    #[\Override]
    protected function tearDown() : void
    {
        // the search index isn't in the transaction
        static::unindexArticles( array_filter([$this->article?->getEntity()]) );
        $this->article = null;

        $connection = static::getEntityManager()->getConnection();
        if( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        parent::tearDown();

        // the next class gets a client that reboots
        static::$client = null;
    }


    private function createArticle(PublishingStatus $status) : void
    {
        static::getEntityManager()->getConnection()->beginTransaction();
        static::$client->disableReboot();

        $articleId =
            static::getFactory()->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                ->setBody('<p>' . self::ABSTRACT . '</p><p>Un articolo di prova.</p>')
                ->setPublishingStatus($status)
                ->addAuthor( static::getUser(User::ID_TESTER) )
                ->save()->getId();

        $this->article = static::getFactory()->createArticle()->load($articleId);
    }


    private function openAs(string $reader, string $url) : Crawler
    {
        $userId = match($reader) {
            'visitor'   => null,
            'author'    => User::ID_TESTER,
            'editor'    => $this->findEditorId(),
            default     => $this->findRegisteredUserId()
        };

        if( $userId !== null ) {
            $this->setLoginCookies($userId);
        }

        return static::$client->request(Request::METHOD_GET, $url);
    }
}
