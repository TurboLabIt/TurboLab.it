<?php
namespace App\Tests\Smoke;

use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;


/**
 * A redirect whose target carries a value taken from the request (a search term, a username) must not put a "." or
 * ".." segment in the path: browsers resolve one away even percent-encoded ("%2E"), so the router's own encoding of
 * them led to another page, and Symfony's router refuses to generate them since 8.1.12 (an exception in dev and test,
 * an empty URL in production, where the RedirectResponse then fails: a 500)
 */
class DotSegmentRedirectTest extends BaseT
{
    #[TestWith(['./configure'])]
    #[TestWith(['cd ../..'])]
    #[TestWith(['C:/Windows/../System32'])]
    #[TestWith(['TCP/IP'])]
    #[TestWith(['C++ & C#: 100%'])]
    #[TestWith(['windows'])]
    public function testTheLegacySearchRedirectKeepsTheTerm(string $term) : void
    {
        $location = $this->legacySearchRedirectLocation($term);
        $this->assertNoDotSegment($location);

        $route = static::getService('router')->match($location);
        $this->assertSame('app_search', $route['_route'], "Wrong route for the term ##$term##, redirected to ##$location##");
        $this->assertSame($term, $route['termToSearch'], "The term ##$term## is lost in the redirect to ##$location##");
    }


    /** a term that is nothing but a dot segment can't travel in the path at all: the search page, without it */
    #[TestWith(['.'])]
    #[TestWith(['..'])]
    public function testTheLegacySearchRedirectOfADotTermIsTheSearchPage(string $term) : void
    {
        $location = $this->legacySearchRedirectLocation($term);
        $this->assertNoDotSegment($location);

        $route = static::getService('router')->match($location);
        $this->assertSame('app_search', $route['_route'], "Wrong route for the term ##$term##, redirected to ##$location##");
        $this->assertSame('', $route['termToSearch'], "Redirected to ##$location##");
    }


    /** no username is "." or "..": phpBB wants 3 characters at least (min_name_chars) */
    #[TestWith(['/utenti/%2E%2E/1'])]
    #[TestWith(['/utenti/%2e/0'])]
    #[TestWith(['/utenti/../1'])]
    public function testAnAuthorPageOfADotSegmentIsNotFound(string $url) : void
    {
        $this->expect404($url);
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
