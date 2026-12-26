<?php
namespace App\Tests\Smoke;

use App\Controller\BaseController;
use App\Service\Cms\Tag;
use App\Service\User;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;


/**
 * A cached page serves every visitor, but its images are linked in the best format the client accepts. The pages used
 * to have a single copy: whoever opened one first, a client that accepts PNG only included, chose the format for
 * everybody until it expired. Now there is a copy for each format.
 *
 * The test env caches nothing, but for a local request with the cache warmer's header: these are such requests.
 */
class PageCacheImageFormatTest extends BaseT
{
    private const string ACCEPT_PNG     = 'text/html,image/png,*/*;q=0.5';
    private const string ACCEPT_AVIF    = 'text/html,image/avif,image/webp,image/png,*/*;q=0.8';

    private ?string $previousAccept     = null;
    private array $arrTagsToClear       = [];


    #[\Override]
    protected function setUp() : void { $this->previousAccept = $_SERVER['HTTP_ACCEPT'] ?? null; }


    // each of the controllers that caches its pages by itself
    public static function pagesProvider() : \Generator
    {
        yield 'homepage'    => [ fn(self $test) : array => [$test->generateUrl(), 'app_home_page_1'] ];
        yield 'news'        => [ fn(self $test) : array => [$test->generateUrl('app_news'), 'app_news_page_1'] ];
        yield 'view'        => [ fn(self $test) : array => [$test->generateUrl('app_views_multi', ['slug' => 'visitati']), 'app_views'] ];
        yield 'feed'        => [ fn(self $test) : array => [$test->generateUrl('app_feed'), 'app_feed'] ];

        yield 'article'     => [ function() : array {
            $article = static::getArticle();
            return [$article->getUrl(), $article->getCacheKey()];
        } ];

        yield 'tag'         => [ function() : array {
            $tag = static::getTag(Tag::ID_WINDOWS);
            return [$tag->getUrl(), $tag->getCacheKey()];
        } ];

        yield 'author'      => [ function() : array {
            $author = static::getUser(User::ID_DEFAULT_ADMIN);
            return [$author->getUrl(), $author->getCacheKey()];
        } ];
    }


    #[DataProvider('pagesProvider')]
    public function testEachClientGetsTheImagesInItsFormat(\Closure $fxGetPage) : void
    {
        [$url, $cacheTag] = $fxGetPage($this);
        $this->clearPages($cacheTag);

        // PNG first: it used to be everybody's. The second visit of each is served by its copy
        foreach(['first', 'second'] as $visit) {

            $this->assertSame(['png'], $this->fetchImageFormats($url, self::ACCEPT_PNG), "$url, PNG only, $visit visit");
            $this->assertSame(['avif'], $this->fetchImageFormats($url, self::ACCEPT_AVIF), "$url, a browser, $visit visit");
        }
    }


    // the tag of a page is its key without the format: with the format in it too, publishing an article would leave the
    // old homepage online. The second page of the news, because no test clears it
    public function testClearingAPageEmptiesAllItsCopies() : void
    {
        // by key: a run that failed here left copies its tag doesn't clear
        $arrKeys = ['app_news_page_2.png', 'app_news_page_2.avif'];
        static::getService(TagAwareCacheInterface::class)->deleteItems($arrKeys);

        $url = $this->generateUrl('app_news', ['page' => 2]);
        $this->fetchImageFormats($url, self::ACCEPT_PNG);
        $this->fetchImageFormats($url, self::ACCEPT_AVIF);

        $this->assertSame([true, true], $this->areCached($arrKeys), "The page must have a copy for each format");

        $this->clearPages('app_news_page_2');
        $this->assertSame([false, false], $this->areCached($arrKeys), "Clearing the page must empty both copies");
    }


    #[\Override]
    protected function tearDown() : void
    {
        if( $this->previousAccept === null ) {
            unset($_SERVER['HTTP_ACCEPT']);
        } else {
            $_SERVER['HTTP_ACCEPT'] = $this->previousAccept;
        }

        if( !empty($this->arrTagsToClear) ) {
            $this->clearPages(...$this->arrTagsToClear);
        }

        // the next test must not send the cache warmer's header
        static::$client = null;
        parent::tearDown();
    }


    /** The formats of the images a page shows, without the animated ones: those are WebP for everybody */
    private function fetchImageFormats(string $url, string $accept) : array
    {
        // Image reads the superglobal, which the test client doesn't touch
        $_SERVER['HTTP_ACCEPT'] = $accept;
        static::$client->setServerParameter('HTTP_' . strtoupper( strtr(BaseController::CACHE_WARMER_HEADER, '-', '_') ), '1');

        $html = $this->fetchHtml($url, toLower: false);
        preg_match_all('~src="[^"]*/immagini/[^"]+\.([a-z]+)"~', $html, $arrMatches);

        $arrFormats = array_diff( array_unique($arrMatches[1]), ['webp'] );
        sort($arrFormats);
        return $arrFormats;
    }


    private function clearPages(string ...$arrTags) : void
    {
        $this->arrTagsToClear = array_unique([...$this->arrTagsToClear, ...$arrTags]);
        static::getService(TagAwareCacheInterface::class)->invalidateTags($arrTags);
    }


    private function areCached(array $arrKeys) : array
    {
        $cache = static::getService(TagAwareCacheInterface::class);
        $this->assertInstanceOf(TagAwareAdapterInterface::class, $cache);
        return array_map($cache->hasItem(...), $arrKeys);
    }
}
