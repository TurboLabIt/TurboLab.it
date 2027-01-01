<?php
namespace App\Tests\Smoke;

use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use App\Service\Cms\Tag;
use App\Service\User;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function Symfony\Component\Clock\now;


/**
 * An article that isn't published, status by status: what its page answers to each reader, and that the homepage, /news,
 * the feeds, a tag's page and the news sitemap leave it out (docs/article-publishing.md).
 *
 * The article is the tester's. It is made in a transaction rolled back after each test, in the connection of the kernel
 * that answers the requests too: no other process sees it
 */
class UnpublishedArticleTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-unpublished-article-';

    // nowhere else on the site
    private const string TEXT = 'zzparagrafo di prova';

    private ?Article $article = null;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        // the client of the test before has a kernel, and a connection, of its own
        static::ensureKernelShutdown();
        static::$client = null;
    }


    public static function readerProvider() : array
    {
        return [
            'a visitor reads no draft'              => [PublishingStatus::DRAFT, 'visitor', false],
            'another member reads no draft'         => [PublishingStatus::DRAFT, 'member', false],
            'its author reads the draft'            => [PublishingStatus::DRAFT, 'author', true],
            'an editor reads the draft'             => [PublishingStatus::DRAFT, 'editor', true],

            'a visitor reads it in review'          => [PublishingStatus::READY_FOR_REVIEW, 'visitor', true],

            'a visitor reads no blocked article'    => [PublishingStatus::KO, 'visitor', false],
            'another member reads no blocked one'   => [PublishingStatus::KO, 'member', false],
            'its author reads the blocked one'      => [PublishingStatus::KO, 'author', true]
        ];
    }


    #[DataProvider('readerProvider')]
    public function testTheTextGoesOnlyToWhoMayReadIt(PublishingStatus $status, string $reader, bool $readsIt) : void
    {
        $this->createArticle($status);

        $expectedHttpStatus = match($status) {
            PublishingStatus::DRAFT => Response::HTTP_SERVICE_UNAVAILABLE,
            PublishingStatus::KO    => Response::HTTP_GONE,
            default                 => Response::HTTP_OK
        };

        // the address of a blocked article depends on who asks: the short one leads each reader to theirs
        $this->setReader($reader);
        static::$client->request(Request::METHOD_GET, '/' . $this->article->getId());
        $this->assertSame(Response::HTTP_MOVED_PERMANENTLY, static::$client->getResponse()->getStatusCode());
        $url = (string)static::$client->getResponse()->headers->get('Location');

        $crawler    = static::$client->request(Request::METHOD_GET, $url);
        $html       = (string)static::$client->getResponse()->getContent();

        $this->assertSame($expectedHttpStatus, static::$client->getResponse()->getStatusCode(), $url);
        $this->assertSame('noindex,nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));

        $this->assertSame($readsIt, str_contains($html, self::TEXT), "The text, for $reader");

        $this->assertSame($readsIt && $reader !== 'visitor', str_contains($html, 'data-revision='), "The editor, for $reader");

        $this->assertStringNotContainsString('id="tli-google-favorites"', $html, "Google's favorites button, for $reader");

        if( $status === PublishingStatus::KO && !$readsIt ) {
            $this->assertStringNotContainsString(self::FIXTURE_TITLE_PREFIX, $html, "The title of a blocked article, for $reader");
        }
    }


    public static function listedStatusProvider() : array
    {
        return [
            // the same article once published: without it, a list that has none of them would pass for a good one
            'published' => [PublishingStatus::PUBLISHED, true, false],

            'draft'     => [PublishingStatus::DRAFT, false, false],
            'in review' => [PublishingStatus::READY_FOR_REVIEW, false, true],
            'blocked'   => [PublishingStatus::KO, false, false]
        ];
    }


    #[DataProvider('listedStatusProvider')]
    public function testTheListsOfWhatIsNewCarryItOnlyOncePublished(
        PublishingStatus $status, bool $isListed, bool $isAmongTheReadyOnes
    ) : void
    {
        $this->createArticle($status);

        $arrUrls = ['/', '/news', '/feed', '/feed/fullfeed', '/sitemap/news.xml', static::getTag(Tag::ID_WINDOWS)->getUrl()];
        foreach($arrUrls as $url) {

            $this->assertSame($isListed, $this->isIn($url), $url);
        }

        // the feed of what waits for an administrator
        $this->assertSame($isAmongTheReadyOnes, $this->isIn('/feed/nuovi-finiti'));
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
                ->setFormat(ArticleFormat::NEWS)
                ->setBody('<p>Un articolo di prova.</p><p>' . self::TEXT . '</p>')
                ->setPublishingStatus($status)
                // published an hour ago, then taken back: without a date, the lists would leave it out for that alone
                ->setPublishedAt( now('-1 hour') )
                ->addAuthor( static::getUser(User::ID_TESTER) )
                ->addTag( static::getTag(Tag::ID_WINDOWS), static::getUser(User::ID_TESTER) )
                ->save()->getId();

        $this->article = static::getFactory()->createArticle()->load($articleId);
    }


    private function isIn(string $url) : bool
    {
        return str_contains($this->fetchHtml($url), $this->article->getTitle());
    }


    private function setReader(string $reader) : void
    {
        if( $reader === 'visitor' ) {
            return;
        }

        $this->setLoginCookies(match($reader) {
            'author'    => User::ID_TESTER,
            'editor'    => $this->findEditorId(),
            default     => $this->findRegisteredUserId()
        });
    }
}
