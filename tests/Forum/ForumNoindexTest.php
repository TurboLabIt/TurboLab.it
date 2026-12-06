<?php
namespace App\Tests\Forum;

use App\Entity\PhpBB\Forum;
use App\Service\Cms\Article;
use App\Tests\BaseT;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\HttpClient;


// phpBB's service pages say noindex (forumintegration's noindex_listener), its index, forums and topics don't. phpBB isn't
// Symfony's, so only through nginx. dev0's nginx adds a noindex of its own to the pages of its whole site, with more
// directives: the listener's is the one with this exact value. Whether robots.txt lets crawlers read it: RobotsTxtTest
class ForumNoindexTest extends BaseT
{
    public static function noindexPathProvider() : Generator
    {
        yield from [
            ['/forum/ucp.php?mode=register'],
            ['/forum/ucp.php?mode=login'],
            ['/forum/memberlist.php?mode=team'],
            ['/forum/search.php'],
            ['/forum/viewonline.php'],
            ['/forum/posting.php?mode=post&f=' . Forum::ID_TLI],
            ['/forum/help/faq'],
            // a redirect, and a route through app.php
            ['/forum/faq.php'],
            ['/forum/app.php/help/faq'],
            ['/forum/user/forgot_password'],
            ['/forum/thankslist'],
            ['/forum/thankslist/givens/121/true'],
            // a guest gets a 401
            ['/forum/feed/topic/14500']
        ];
    }


    #[DataProvider('noindexPathProvider')]
    public function testNoindex(string $path) : void
    {
        [$status, $robots] = $this->getRobotsTagThroughNginx($path);
        $this->assertLessThan(500, $status, "Failing path: $path");
        $this->assertContains('noindex', $robots, "Failing path: $path");
    }


    public function testIndexAndTopicsStayIndexable() : void
    {
        // the listener matches prefixes: a wrong one could take the forum out of Google
        $arrPaths = [
            '/forum/',
            '/forum/index.php',
            '/forum/viewforum.php?f=' . Forum::ID_TLI,
            (string)static::getArticle(Article::ID_QUALITY_TEST)->getCommentsUrl()
        ];

        foreach($arrPaths as $path) {

            [$status, $robots] = $this->getRobotsTagThroughNginx($path);
            $this->assertSame(200, $status, "Failing path: $path");
            $this->assertNotContains('noindex', $robots, "Failing path: $path");
        }
    }


    protected function getRobotsTagThroughNginx(string $pathOrUrl) : array
    {
        $url = str_starts_with($pathOrUrl, 'https://') ? $pathOrUrl : 'https://' . $_ENV["APP_SITE_DOMAIN"] . $pathOrUrl;

        $response =
            HttpClient::create([
                'max_redirects' => 0,
                'verify_peer'   => false,
                'verify_host'   => false
            ])->request('GET', $url);

        return [$response->getStatusCode(), $response->getHeaders(false)['x-robots-tag'] ?? []];
    }
}
