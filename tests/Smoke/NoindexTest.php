<?php
namespace App\Tests\Smoke;

use App\Service\Cms\Article;
use App\Tests\BaseT;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\HttpClient;


// what NoindexListener keeps out of the search results, and what it must leave alone. Downloads sent through
// X-Sendfile: FileTest. Whether robots.txt lets crawlers read it: RobotsTxtTest
class NoindexTest extends BaseT
{
    public static function noindexPathProvider() : Generator
    {
        yield from [
            ['/ajax/userbar'],
            ['/ajax/editor/tags/'],
            // TLI1's editor: only a 404 is left
            ['/editor/'],
            // a Download that doesn't exist
            ['/scarica/9999']
        ];
    }


    #[DataProvider('noindexPathProvider')]
    public function testNoindex(string $path) : void
    {
        $this->browse($path);
        $this->assertResponseHeaderSame('x-robots-tag', 'noindex', "Failing path: $path");
    }


    public function testPagesStayIndexable() : void
    {
        // the listener matches prefixes: a wrong one could take the whole site out of Google
        $arrUrls = [
            $this->generateUrl(),
            static::getArticle(Article::ID_QUALITY_TEST)->getUrl(),
            static::getTag()->getUrl()
        ];

        foreach($arrUrls as $url) {

            $this->browse($url);
            $this->assertResponseIsSuccessful("Failing URL: $url");
            $this->assertResponseNotHasHeader('x-robots-tag', "Failing URL: $url");
        }
    }


    // not Symfony's, so only through nginx. dev0's nginx adds a noindex of its own to the pages of its whole site: the
    // special page's is the one with this exact value
    public function testSpecialPagesAreNoindex() : void
    {
        $url = static::getArticle(Article::ID_QUALITY_TEST)->getCommentsAjaxLoadingUrl();
        $this->assertNotEmpty($url);

        $response =
            HttpClient::create([
                'max_redirects' => 0,
                'verify_peer'   => false,
                'verify_host'   => false
            ])->request('GET', $url);

        $this->assertSame(200, $response->getStatusCode(), "Failing URL: $url");
        $this->assertContains('noindex', $response->getHeaders()['x-robots-tag'] ?? [], "Failing URL: $url");
    }
}
