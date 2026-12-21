<?php
namespace App\Tests\Security;

use App\Security\phpBBCookiesAuthenticator;
use App\Service\User;
use App\Tests\BaseT;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;


/**
 * 🔒 REGRESSION GUARD — docs/security-audit.md finding #48
 * ("Login "Ricordami" valido sul sito anche senza il cookie _sid: il logout dal sito non ne cancella la chiave",
 * RESOLVED 2026-12-21).
 *
 * phpBB takes the "u" and "k" cookies for a "remember me" login only next to a "sid" cookie: without one, or with an
 * empty one, its session_begin() ignores both. The value can be anything, also the id of a session that is gone
 * (RememberMeLoginTest), but the cookie must be there.
 *
 * The site, which reads the same cookies, took "u" and "k" alone for a login: it saw a user where phpBB, given the
 * same cookies, saw a guest. So the logout special page (LogoutKillsPhpBBSessionTest) found nobody to log out, and the
 * "remember me" key outlived the site's logout.
 *
 * Now the site asks for the cookie too. Each test sends a valid key with its user ID: without the "sid" cookie the
 * userbar must be the anonymous one (it was the user's); with a "sid" that names no session it must still be the
 * user's, or the fix would be refusing every "remember me" login.
 */
class RememberMeLoginNeedsSessionCookieTest extends BaseT
{
    private array $arrRawKeys = [];


    public static function missingSessionCookieProvider() : array
    {
        return [
            'no "sid" cookie'       => [null],
            'an empty "sid" cookie' => [''],
            'a blank "sid" cookie'  => [' '],
        ];
    }


    #[DataProvider('missingSessionCookieProvider')]
    public function testAKeyWithoutTheSessionCookieDoesntLogIn(?string $sessionCookie) : void
    {
        $crawler = $this->requestUserbarWithAKey($sessionCookie);

        $this->assertCount(1, $crawler->filter('#tli-userbar.user-anonymous'),
            'A "remember me" key logged in on the site without the "sid" cookie phpBB needs beside it (security-audit #48)');
    }


    public function testTheSameKeyWithASessionCookieStillLogsIn() : void
    {
        // no phpbb_sessions row has this id: the cookie is asked for, never looked up
        $crawler = $this->requestUserbarWithAKey( bin2hex(random_bytes(16)) );

        $this->assertCount(0, $crawler->filter('#tli-userbar.user-anonymous'),
            'A "remember me" key with a "sid" cookie beside it no longer logs in on the site');

        $this->assertSame(static::getUser(User::ID_TESTER)->getUsername() . '!', $crawler->filter('#tli-userbar strong')->text());
    }


    //<editor-fold defaultstate="collapsed" desc="*** 👷 Fixtures and helpers ***">
    // the tester's ID, a key of theirs (the row phpBB's set_login_key() writes: the md5 of what goes in the "k" cookie)
    // and, unless null, the "sid" cookie
    private function requestUserbarWithAKey(?string $sessionCookie) : Crawler
    {
        $rawKey = 'tli-test-needs-sid-' . bin2hex(random_bytes(8));
        $this->arrRawKeys[] = $rawKey;

        $this->getConnection()->executeStatement(
            "INSERT INTO " . $this->forumTable('sessions_keys') . " (key_id, user_id, last_ip, last_login)
            VALUES (MD5(?), ?, '127.0.0.1', UNIX_TIMESTAMP())",
            [$rawKey, User::ID_TESTER]
        );

        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');

        $cookieBasename = phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB;
        $cookieJar      = static::$client->getCookieJar();
        $cookieJar->set( new Cookie($cookieBasename . 'u', (string)User::ID_TESTER) );
        $cookieJar->set( new Cookie($cookieBasename . 'k', $rawKey) );

        if( $sessionCookie !== null ) {
            $cookieJar->set( new Cookie($cookieBasename . 'sid', $sessionCookie) );
        }

        $crawler =
            static::$client->request('POST', '/ajax/userbar', ['originUrl' => 'https://' . $_ENV["APP_SITE_DOMAIN"] . '/']);

        $this->assertResponseIsSuccessful();
        return $crawler;
    }


    #[\Override]
    protected function tearDown() : void
    {
        foreach($this->arrRawKeys as $rawKey) {
            $this->getConnection()->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions_keys') . " WHERE key_id = MD5(?)", [$rawKey]
            );
        }

        parent::tearDown();
    }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }


    private function forumTable(string $tableName) : string
    {
        return $_ENV["APP_FORUM_DB_NAME"] . ".phpbb_" . $tableName;
    }
    //</editor-fold>
}
