<?php
namespace App\Tests\Smoke;

use App\Service\Cms\Tag;
use App\Tests\BaseT;
use Symfony\Component\DomCrawler\Crawler;


/**
 * app.css (Bootstrap, the theme, Font Awesome, our own: over 500 KB) is a file a browser downloads once for the whole site.
 * From July to December 2026 it was inlined in every page, for the Core Web Vitals: every article was a document of
 * about 700 KB, never cached, and Bing reports a page that big ("HTML size is too long") and may not read all of it. What
 * the inline gave, the title in the first frame, comes from <link rel="expect" blocking="render"> now: an article's first
 * paint waits for its title, its LCP (Chrome only, the browser that measures the Core Web Vitals). Each page's own
 * stylesheet, a few KB, stays inline after it: a second file would hold the first paint of every visit.
 */
class StylesheetTest extends BaseT
{
    // a page's own stylesheet: the biggest, /statistiche's, is 13 KB
    private const int INLINE_CSS_MAX_BYTES = 30 * 1024;


    public function testTheSiteStylesheetIsAFileOfItsOwn() : void
    {
        $arrUrls = [
            $this->generateUrl(),
            static::getArticleWithAds()->getUrl(),
            static::getTag(Tag::ID_WINDOWS)->getUrl(),
            $this->generateUrl('app_news'),
            $this->generateUrl('app_info'),
            $this->generateUrl('app_search', ['termToSearch' => 'windows']),
        ];

        foreach($arrUrls as $url) {

            $head = $this->fetchDomNode($url, 'head');
            $this->assertCount(1, $head->filter('link[rel="stylesheet"][href^="/build/app."]'), "$url must link the site's stylesheet, once");

            $inlineBytes = array_sum( $head->filter('style')->each(fn(Crawler $style) => strlen($style->text(null, false))) );
            $this->assertLessThan(self::INLINE_CSS_MAX_BYTES, $inlineBytes, "$url carries $inlineBytes bytes of CSS in its HTML: the site's stylesheet again?");
        }

        $css = $this->fetchStyles($arrUrls[0]);
        $this->assertStringContainsString('Bootstrap', $css, "The site's stylesheet must hold Bootstrap");
        $this->assertStringContainsString('.trending-news-item', $css, "... and the theme");
    }


    public function testAnArticleFirstPaintWaitsForItsTitle() : void
    {
        $url    = static::getArticleWithAds()->getUrl();
        $page   = $this->fetchDomNode($url);

        $this->assertCount(1, $page->filter('head link[rel="expect"][href="#tli-article-title"][blocking="render"]'),
            "The first paint of $url must wait for the title, or it can come out in the next frame: LCP 5 s instead of 1.5 in Lighthouse");
        $this->assertCount(1, $page->filter('h1#tli-article-title'), "The title of $url is what the first paint waits for");
    }
}
