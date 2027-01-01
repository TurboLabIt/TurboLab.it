<?php
namespace App\Tests\Smoke;

use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use App\Service\Cms\Tag;
use App\Service\Newsletter;
use App\Tests\BaseT;
use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

use function Symfony\Component\Clock\now;


/**
 * What search engines need to treat an article as news: structured data, large image previews
 * and a Google News sitemap.
 */
class SeoNewsTest extends BaseT
{
    use ClockSensitiveTrait;


    protected function extractStructuredData(string $html) : ?array
    {
        if( !preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $arrMatches) ) {
            return null;
        }

        // the edge-case title must survive inside a <script>: nothing in the JSON may close it or open a tag
        $this->assertStringNotContainsString('<', $arrMatches[1]);

        return json_decode($arrMatches[1], true, 512, JSON_THROW_ON_ERROR);
    }


    public function testArticlePageCarriesStructuredDataAndMeta() : void
    {
        $article = static::getArticle();
        $html    = $this->fetchHtml($article->getUrl(), Request::METHOD_GET, false);

        $this->assertStringContainsString('<meta name="robots" content="index,follow,max-image-preview:large">', $html);
        $this->assertStringContainsString('<meta property="og:type" content="article">', $html);
        $this->assertStringContainsString('<meta property="article:published_time" content="', $html);
        $this->assertStringContainsString('<meta property="article:modified_time" content="', $html);

        $arrData = $this->extractStructuredData($html);
        $this->assertNotNull($arrData, "No JSON-LD on " . $article->getUrl());

        $this->assertSame('Article', $arrData['@type']);
        $this->assertSame($article->getTitle(), $arrData['headline']);
        $this->assertSame($article->getUrl(), $arrData['mainEntityOfPage']['@id']);
        $this->assertSame($article->getPublishedAt()->format(DATE_ATOM), $arrData['datePublished']);
        $this->assertGreaterThanOrEqual($arrData['datePublished'], $arrData['dateModified']);
        $this->assertNotEmpty($arrData['image'][0]);
        $this->assertNotEmpty($arrData['author'][0]['name']);
        $this->assertSame('TurboLab.it', $arrData['publisher']['name']);
    }


    /** the newsletters are copies of other pages: out of the search engines, unlike the guide that carries the same tag */
    public function testANewsletterIsNoindexAndTheGuideToItIsNot() : void
    {
        $arrNewsletterIds =
            static::getEntityManager()->getConnection()->fetchFirstColumn(
                'SELECT id FROM article WHERE title LIKE ? AND publishing_status = ? AND published_at < ? ORDER BY id DESC LIMIT 1',
                [Newsletter::TITLE . '%', PublishingStatus::PUBLISHED->value, now('-7 days')->format('Y-m-d H:i:s')]
            );
        $this->assertNotEmpty($arrNewsletterIds, 'No newsletter on the site in this database');

        $arrExpectedRobots = [
            (int)$arrNewsletterIds[0]   => 'noindex,follow',
            Article::ID_NEWSLETTER      => 'index,follow,max-image-preview:large'
        ];

        foreach($arrExpectedRobots as $articleId => $expectedRobots) {

            $article = static::getArticle($articleId);
            $this->assertArrayHasKey(Tag::ID_NEWSLETTER_TLI, $article->getTags(), "Article $articleId");

            $page = $this->fetchDomNode( $article->getUrl() );
            $this->assertSame($expectedRobots, $page->filter('meta[name="robots"]')->attr('content'), $article->getUrl());
        }
    }


    public function testNewsIsMarkedAsNewsArticle() : void
    {
        $news =
            static::getArticleCollection()->loadLatestNewsPublished()->first()
                ?? $this->markTestSkipped('No published news in this database');

        $this->assertSame('NewsArticle', $news->getStructuredData()['@type']);
    }


    public function testHomePageAllowsLargeImagePreviews() : void
    {
        $html = $this->fetchHtml('/', Request::METHOD_GET, false);
        $this->assertStringContainsString('<meta name="robots" content="index,follow,max-image-preview:large">', $html);
        $this->assertStringContainsString('<meta property="og:type" content="website">', $html);
        $this->assertNull($this->extractStructuredData($html));
    }


    public function testNewsSitemapListsAnArticleJustOut() : void
    {
        $article    = static::getArticle(Article::ID_ABOUT_US);
        $arrSitemap = $this->fetchNewsSitemap( $article->getPublishedAt()->modify('+1 hour') );

        $this->assertArrayHasKey($article->getUrl(), $arrSitemap, 'Published an hour ago, not in the news sitemap');
        $this->assertSame($article->getTitle(), $arrSitemap[ $article->getUrl() ]['title']);
        $this->assertEquals($article->getPublishedAt(), $arrSitemap[ $article->getUrl() ]['publishedAt']);
    }


    public static function notNewsProvider() : iterable
    {
        yield 'newsletter'          => [Tag::ID_NEWSLETTER_TLI];
        yield 'sponsored article'   => [Tag::ID_SPONSOR];
    }


    #[DataProvider('notNewsProvider')]
    public function testNewsSitemapLeavesOutWhatIsNotNews(int $tagId) : void
    {
        $article    = static::getArticleCollection()->loadByTag( static::getTag($tagId) )->first();
        $arrSitemap = $this->fetchNewsSitemap( $article->getPublishedAt()->modify('+1 hour') );

        $this->assertArrayNotHasKey($article->getUrl(), $arrSitemap);
    }


    /**
     * What the news sitemap lists at a given time, by URL. Never at the real time: the sitemap is rightly empty whenever
     * nothing came out in the last two days (a quiet weekend, an old copy of the database), and an empty one passes any check
     */
    protected function fetchNewsSitemap(DateTimeImmutable $at) : array
    {
        static::mockTime($at);

        $xml = $this->fetchHtml('/sitemap/news.xml', Request::METHOD_GET, false);
        $this->assertResponseHeaderSame('content-type', 'application/xml');

        $doc = new DOMDocument();
        $this->assertTrue($doc->loadXML($xml), 'The news sitemap is not well-formed XML');

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xpath->registerNamespace('news', 'http://www.google.com/schemas/sitemap-news/0.9');

        $this->assertSame('urlset', $doc->documentElement->localName);

        $arrSitemap = [];
        foreach($xpath->query('//s:url') as $urlNode) {

            $url = $xpath->evaluate('string(s:loc)', $urlNode);
            $this->assertNotEmpty($url);
            $this->assertSame('TurboLab.it', $xpath->evaluate('string(news:news/news:publication/news:name)', $urlNode));
            $this->assertSame('it', $xpath->evaluate('string(news:news/news:publication/news:language)', $urlNode));

            $title = $xpath->evaluate('string(news:news/news:title)', $urlNode);
            $this->assertNotEmpty($title);
            $this->assertNoEntities($title);

            // Google News ignores anything older than two days: the sitemap must not list it
            $publishedAt = new DateTimeImmutable( $xpath->evaluate('string(news:news/news:publication_date)', $urlNode) );
            $this->assertGreaterThanOrEqual(now('-2 days'), $publishedAt);
            $this->assertLessThanOrEqual(now(), $publishedAt);

            $arrSitemap[$url] = ['title' => $title, 'publishedAt' => $publishedAt];
        }

        return $arrSitemap;
    }


    public function testNewsSitemapIsDeclaredInRobotsTxt() : void
    {
        $robotsTxt = file_get_contents( static::getProjectFilePath('public/misc/robots.txt') );
        $this->assertStringContainsString('Sitemap: https://turbolab.it/sitemap/news.xml', $robotsTxt);
    }
}
