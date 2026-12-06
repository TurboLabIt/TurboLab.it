<?php
namespace App\Tests\Smoke;

use App\Service\Cms\Article;
use App\Service\Cms\Tag;
use App\Tests\BaseT;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;


/**
 * The ad-blocker warning (templates/ads/handstop.html.twig) is one bar per page, fixed at the bottom of the screen, where
 * the sticky ad would be: economics.js shows it 7 s after load when no ad arrived, and hides it for 3 days on request.
 * It used to sit in the page, once per ad (between the header and the text, before the squares and in the side column;
 * at the top of the forum and after a topic's first post), so whoever was still at the top saw the page jump as it
 * appeared: CLS 0.33 on a phone, 0.48 on the forum, for every reader with an ad blocker. Fixed, it moves nothing.
 *
 * Who gets no ads gets no bar either: ArticleShowAdsTest and StaffNoAdsTest count it among the ad parts.
 */
class AdBlockerBarTest extends BaseT
{
    public function testOneBarAfterTheFooter() : void
    {
        $arrUrls = [
            $this->generateUrl(),
            static::getArticleWithAds()->getUrl(),
            static::getTag(Tag::ID_WINDOWS)->getUrl(),
            $this->generateUrl('app_info'),
        ];

        foreach($arrUrls as $url) {

            $bar = $this->assertIsTheBar( $this->fetchDomNode($url), $url );

            $this->assertSame('body', $bar->ancestors()->first()->nodeName(), "The bar on $url must be a child of <body>, out of the page's content");
            $this->assertCount(1, $bar->previousAll()->filter('footer.footer-area'),
                "The bar on $url must come after the site's footer: at the bottom of the screen, and last in reading order");
        }
    }


    public function testTheBarIsFixedAtTheBottom() : void
    {
        // the stylesheet inlined in every page: a bar in the flow of the page would move it again as it appears
        $url    = static::getArticleWithAds()->getUrl();
        $html   = $this->fetchHtml($url, toLower: false);

        preg_match_all('/\.tli-handstop\s*\{([^}]*)\}/', $html, $matches);
        $this->assertNotEmpty($matches[1], "The bar's own rule is missing from the stylesheet of $url");

        $declarations = implode(';', $matches[1]);
        $this->assertMatchesRegularExpression('/position:\s*fixed/', $declarations, "The bar must be fixed, out of the page's flow ($url)");
        $this->assertDoesNotMatchRegularExpression('/position:\s*(?!fixed)[a-z]/', $declarations, "The bar must stay fixed at every width ($url)");
        $this->assertMatchesRegularExpression('/(^|[;\s])(bottom:\s*0|inset:)/', $declarations, "The bar must sit at the bottom of the screen ($url)");
        $this->assertMatchesRegularExpression('/display:\s*none/', $declarations, "The bar must stay hidden until economics.js shows it ($url)");
    }


    public function testOneBarOnTheForum() : void
    {
        // phpBB isn't Symfony's, so only through nginx. A topic used to get three: at the top, after the first post, at the end
        $arrPaths = [
            '/forum/',
            (string)static::getArticle(Article::ID_QUALITY_TEST)->getCommentsUrl()
        ];

        $client = HttpClient::create(['verify_peer' => false, 'verify_host' => false]);

        foreach($arrPaths as $path) {

            $url = str_starts_with($path, 'https://') ? $path : 'https://' . $_ENV["APP_SITE_DOMAIN"] . $path;

            $response = $client->request('GET', $url);
            $this->assertSame(200, $response->getStatusCode(), "Failing path: $url");

            $this->assertIsTheBar( new Crawler($response->getContent()), $url );
        }
    }


    private function assertIsTheBar(Crawler $page, string $url) : Crawler
    {
        $bar = $page->filter('.tli-handstop');
        $this->assertCount(1, $bar, "$url must carry exactly one ad-blocker warning: the bar");
        $this->assertSame('aside', $bar->nodeName(), "The bar on $url must be an <aside>");

        $this->assertCount(1, $bar->filter('a[href="/3557"]'), "The bar on $url must link the guide to the ad blocker's exceptions");
        $this->assertCount(1, $bar->filter('a[href="/dona"]'), "The bar on $url must link the donations");

        $button = $bar->filter('button.economics-hide-handstop[type="button"]');
        $this->assertCount(1, $button, "The bar on $url must have its button to hide it");
        $this->assertStringContainsString('Nascondi avviso per 3 giorni', $button->text(), "The button on $url must say what it does");

        return $bar;
    }
}
