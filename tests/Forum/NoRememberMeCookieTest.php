<?php
namespace App\Tests\Forum;

use App\Security\phpBBCookiesAuthenticator;
use App\Tests\BaseT;
use Symfony\Component\HttpClient\HttpClient;


/**
 * The login without "remember me" sets a workaround cookie on path=/ (special-pages/login.php); the authenticator
 * deletes it when the phpBB cookies are gone. A deletion that names no path reaches only the folder of the page that
 * sent it (RFC 6265 default-path: /cerca for /cerca/prova), so the browser kept the cookie and every later page sent
 * the same useless deletion again
 */
class NoRememberMeCookieTest extends BaseT
{
    public function testTheDeletionCoversTheWholeSite() : void
    {
        $cookieName = phpBBCookiesAuthenticator::COOKIE_NO_REMEMBER_ME_WORKAROUND;

        $response =
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 10, 'max_redirects' => 0])
                ->request('GET', $this->generateUrl() . 'cerca/prova', ['headers' => ['Cookie' => "$cookieName=stale"]]);

        $arrDeletions =
            array_values(array_filter(
                $response->getHeaders(false)['set-cookie'] ?? [],
                fn(string $header) => str_starts_with($header, "$cookieName=")
            ));

        $this->assertCount(1, $arrDeletions);
        $this->assertMatchesRegularExpression('/;\s*path=\/\s*(;|$)/i', $arrDeletions[0]);
        $this->assertMatchesRegularExpression('/;\s*Max-Age=0\s*(;|$)/i', $arrDeletions[0]);
    }
}
