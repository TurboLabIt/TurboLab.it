<?php
namespace App\Tests\Smoke;

use App\Service\User;
use App\Tests\BaseT;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;


/**
 * A redirect whose target carries a value taken from the request (a search term, a username) must not put a "." or
 * ".." segment in the path: browsers resolve one away even percent-encoded ("%2E"), so the router's own encoding of
 * them led to another page, and Symfony's router refuses to generate them since 8.1.12 (an exception in dev and test,
 * an empty URL in production, where the RedirectResponse then fails: a 500). Since 8.2.1 it doesn't match them either,
 * even with the slash encoded, as every search box of the site sends it: a 404 for who searched "./configure". A term
 * with such a segment is searched from the query string, where SearchDotSegmentListener moves it
 */
class DotSegmentRedirectTest extends BaseT
{
    #[TestWith(['TCP/IP'])]
    #[TestWith(['C++ & C#: 100%'])]
    #[TestWith(['windows'])]
    // the same characters, no segment
    #[TestWith(['cartella/.nascosta'])]
    #[TestWith(['a/..b/...'])]
    public function testTheLegacySearchRedirectKeepsTheTerm(string $term) : void
    {
        $location = $this->legacySearchRedirectLocation($term);
        $this->assertNoDotSegment($location);

        $route = static::getService('router')->match($location);
        $this->assertSame('app_search', $route['_route'], "Wrong route for the term ##$term##, redirected to ##$location##");
        $this->assertSame($term, $route['termToSearch'], "The term ##$term## is lost in the redirect to ##$location##");
    }


    public static function dotSegmentTermProvider() : Generator
    {
        $arrEndpoints   = ['/cerca', '/cerca/ajax/serp', '/cerca/ajax/forum', '/cerca/ajax/link-article', '/cerca/ajax/link-file'];
        $arrTerms       = ['./configure', 'cd ../..', 'C:/Windows/../System32', '/./', '.', '..'];

        foreach($arrEndpoints as $endpoint) {
            foreach($arrTerms as $term) {
                yield "$term on $endpoint" => [$endpoint, $term];
            }
        }
    }


    /** as search.js and the others send it: one encoded segment, then their own parameters */
    #[DataProvider('dotSegmentTermProvider')]
    public function testATermWithADotSegmentMovesToTheQueryString(string $endpoint, string $term) : void
    {
        $this->browseEndpoint( $this->asIs("$endpoint/" . rawurlencode($term) . '?format=2&sort=date') );
        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);

        $location = (string)static::$client->getResponse()->headers->get('Location');
        $this->assertSame($endpoint, parse_url($location, PHP_URL_PATH));

        parse_str( (string)parse_url($location, PHP_URL_QUERY), $arrQueryString);
        $this->assertSame(['query' => $term, 'format' => '2', 'sort' => 'date'], $arrQueryString);

        // an answer, not another redirect
        $this->browseEndpoint($location);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }


    #[TestWith(['./configure'])]
    #[TestWith(['cd ../..'])]
    #[TestWith(['..'])]
    public function testTheSearchPageKeepsATermWithADotSegment(string $term) : void
    {
        $page = $this->fetchDomNode('/cerca?query=' . rawurlencode($term));
        $this->assertSame($term, $page->filter('#tli-search-input')->attr('value'));
        $this->assertSame("Risultati della ricerca per: $term", $page->filter('h1')->text());
    }


    /** both search engines skip the punctuation: the same results as without it, so the term did get there */
    #[TestWith(['/cerca/ajax/serp', 'flex', 'ChromeOS Flex'])]
    #[TestWith(['/cerca/ajax/forum', 'flex', 'ChromeOS Flex'])]
    #[TestWith(['/cerca/ajax/link-article', 'flex', 'ChromeOS Flex'])]
    #[TestWith(['/cerca/ajax/link-file', 'rufus', 'Rufus'])]
    public function testATermWithADotSegmentFindsWhatItFindsWithoutIt(string $endpoint, string $term, string $mustContain) : void
    {
        $arrResults = [];
        foreach(["$endpoint?query=" . rawurlencode("./$term"), "$endpoint/$term"] as $url) {

            $this->browseEndpoint($url);
            $this->assertResponseIsSuccessful("Failing URL: $url");
            $arrResults[] = (string)static::$client->getResponse()->getContent();
        }

        $this->assertStringContainsString($mustContain, $arrResults[0]);
        $this->assertSame($arrResults[1], $arrResults[0]);
    }


    /** no username is "." or "..": phpBB wants 3 characters at least (min_name_chars) */
    #[TestWith(['/utenti/%2E%2E/1'])]
    #[TestWith(['/utenti/%2e/0'])]
    #[TestWith(['/utenti/../1'])]
    public function testAnAuthorPageOfADotSegmentIsNotFound(string $url) : void
    {
        $this->expect404( $this->asIs($url) );
    }


    /**
     * The full address, for the test client to send it as it is: since 8.2.3 it resolves the "." and ".." segments of a
     * relative one, as a browser does, and the site would never see them. Other clients (curl --path-as-is, bots) send them
     */
    protected function asIs(string $path) : string { return 'https://' . $_ENV["APP_SITE_DOMAIN"] . $path; }


    /** as a visitor, but for the Downloads: only who is logged in gets an answer there */
    protected function browseEndpoint(string $url) : void
    {
        if( !str_contains($url, '/cerca/ajax/link-file') ) {

            $this->browse($url);
            return;
        }

        $this->loginBrowserAs(User::ID_TESTER);
        static::$client->request(Request::METHOD_GET, $url);
    }


    protected function legacySearchRedirectLocation(string $term) : string
    {
        $this->browse('/cerca?query=' . rawurlencode($term));
        $this->assertResponseStatusCodeSame(Response::HTTP_MOVED_PERMANENTLY, "No redirect for the term ##$term##");

        $location = (string)static::$client->getResponse()->headers->get('Location');
        $this->assertStringStartsWith('/cerca', $location);

        return $location;
    }


    /** the dot segments of the WHATWG URL standard, which browsers follow: ".", "..", and the same with "%2e" */
    protected function assertNoDotSegment(string $url) : void
    {
        $path = (string)parse_url($url, PHP_URL_PATH);

        foreach( explode('/', $path) as $segment ) {

            $dots = str_ireplace('%2e', '.', $segment);
            $this->assertNotContains($dots, ['.', '..'], "The browser would resolve the ##$segment## segment of ##$url## away");
        }
    }
}
