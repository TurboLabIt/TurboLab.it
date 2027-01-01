<?php
namespace App\Tests\Smoke;

use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\User;
use App\Tests\BaseT;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function Symfony\Component\Clock\now;


/**
 * The readings of an article, which each page asks for as it loads (assets/js/visit-on-load.js): a reader counts once a
 * day, whoever they are; crawlers, the box itself and the articles nobody can read yet don't count.
 *
 * The article is the test's own, published 20 days ahead: readable by everyone, in no list of the latest ones. Its visits
 * are deleted with it
 */
class VisitCounterTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-visit-counter-';

    // addresses reserved for documentation (RFC 5737): nobody's
    private const string READER_IP      = '203.0.113.7';
    private const string OTHER_IP       = '203.0.113.8';

    private const string BROWSER        = 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0';
    private const string CRAWLER        = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    private int $articleId;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        $this->articleId =
            static::getFactory()->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                ->setPublishingStatus(PublishingStatus::PUBLISHED)
                ->setPublishedAt( now('+20 days') )
                ->addAuthor( static::getUser(User::ID_SYSTEM) )
                ->save()->getId();

        // a visitor, in a kernel that hasn't the article in memory
        static::ensureKernelShutdown();
        static::$client = null;
        static::getEntityManager();
    }


    public function testAReaderCountsOnceADay() : void
    {
        $this->assertSame(['views' => 1, 'new' => 1], $this->visit());
        $this->assertSame(['views' => 1, 'new' => 0], $this->visit(), "A page reloaded isn't another reading");

        $this->ageTheVisits(23);
        $this->assertSame(['views' => 1, 'new' => 0], $this->visit());

        $this->ageTheVisits(2);
        $this->assertSame(['views' => 2, 'new' => 1], $this->visit(), "A day later it is a new reading");

        $this->assertSame(['views' => 3, 'new' => 1], $this->visit(self::OTHER_IP), "Another reader");
        $this->assertSame(3, $this->fetchViews());
    }


    public function testALoggedInReaderCountsOnceFromTwoAddresses() : void
    {
        $this->setLoginCookies(User::ID_TESTER);

        // from home, then from the phone
        $this->assertSame(['views' => 1, 'new' => 1], $this->visit());
        $this->assertSame(['views' => 1, 'new' => 0], $this->visit(self::OTHER_IP));
        $this->assertSame(1, $this->fetchViews());
    }


    public function testCrawlersAndTheBoxItselfDontCount() : void
    {
        $this->assertSame(['views' => null, 'new' => null], $this->visit(self::READER_IP, self::CRAWLER));
        $this->assertSame(['views' => null, 'new' => null], $this->visit('127.0.0.1'));
        $this->assertSame(0, $this->fetchViews());
    }


    public function testAnArticleNobodyCanReadYetDoesntCount() : void
    {
        // a draft for this test only: the first request is still in this kernel, hence in the transaction
        $this->getConnection()->beginTransaction();
        $this->getConnection()->update('article', ['publishing_status' => PublishingStatus::DRAFT->value], ['id' => $this->articleId]);

        $this->assertSame(['views' => 0, 'new' => 0], $this->visit());
        $this->assertSame(0, $this->fetchViews());
    }


    #[\Override]
    protected function tearDown() : void
    {
        if( $this->getConnection()->isTransactionActive() ) {
            $this->getConnection()->rollBack();
        }

        static::deleteTestArticles(self::FIXTURE_TITLE_PREFIX, isset($this->articleId) ? [$this->articleId] : []);
        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures and requests ***">
    private function visit(string $ipAddress = self::READER_IP, string $userAgent = self::BROWSER) : array
    {
        // the crawlers are told from PHP's own $_SERVER, which the test client doesn't fill
        $originalUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;

        try {
            static::$client->request(
                Request::METHOD_POST, '/ajax/count-visit', ['cmsType' => 'article', 'cmsId' => $this->articleId], [],
                ['REMOTE_ADDR' => $ipAddress, 'HTTP_USER_AGENT' => $userAgent]
            );

        } finally {

            if( $originalUserAgent === null ) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $originalUserAgent;
            }
        }

        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());
        $arrAnswer = json_decode((string)static::$client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return ['views' => $arrAnswer['views'], 'new' => $arrAnswer['new']];
    }


    private function ageTheVisits(int $hours) : void
    {
        $this->getConnection()->executeStatement(
            "UPDATE visit SET updated_at = updated_at - INTERVAL ? HOUR WHERE article_id = ?", [$hours, $this->articleId]
        );
    }


    private function fetchViews() : int
    {
        return (int)$this->getConnection()->fetchOne("SELECT views FROM article WHERE id = ?", [$this->articleId]);
    }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }
    //</editor-fold>
}
