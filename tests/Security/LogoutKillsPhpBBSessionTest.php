<?php
namespace App\Tests\Security;

use App\Security\phpBBCookiesAuthenticator;
use App\Service\User;
use App\Tests\BaseT;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;


/**
 * Anti-regression guard for docs/security-audit.md finding #15
 * ("Logout dal sito non terminava la sessione phpBB server-side") — RESOLVED, unguarded until now.
 *
 * The site's logout used to clear the browser's cookies only: the phpbb_sessions row and the "remember me" key stayed
 * valid. The fix is phpBBCookiesAuthenticator::onLogout(), a LogoutEvent listener: it POSTs the browser's cookies to the
 * loopback-only special page /ajax/logout/, where phpBB's session_kill() deletes both rows, then expires the cookies.
 *
 * Nothing else sees that hook run: LogoutCsrfTest gets the 302 the firewall sends anyway, and in the test kernel
 * onLogout() has no cookies to forward. The listener is a global one that SecurityBundle copies onto the firewall's own
 * dispatcher, where LogoutEvent is dispatched; Symfony 8.2 compiles the dispatchers' listeners, so a wiring change
 * would leave /logout answering 302 while phpBB keeps the user logged in.
 *
 * Black-box, through nginx and PHP-FPM like a browser (the hook calls phpBB over HTTP, and the CLI can't set cookies
 * once PHPUnit has printed): a forged "remember me" login, a same-origin POST to /logout with the stateless token, then
 * both rows must be gone. Skipped when the site doesn't answer.
 *
 * 🔒 Also the guard of finding #49 ("Login "Ricordami" riconosciuto dal sito con cookie che phpBB legge diversamente:
 * il logout dal sito non ne cancella la chiave", RESOLVED 2026-12-21). phpBB reads the same cookies its own way: when
 * the "sid" names a live session it never looks at the key, and its input filter can change a value the site took as
 * it was. With such cookies the site logged the user in with the key, /ajax/logout/ found a guest, and the key outlived
 * the site's logout. onLogout() now asks again while the key still logs in, with cookies of its own making: the user
 * ID, the key and a "sid" that names no session, which is what phpBB gets once its garbage collection has deleted a
 * session. testLogoutKillsAKeyPhpBBDoesntFindInTheCookies has the cases.
 */
class LogoutKillsPhpBBSessionTest extends BaseT
{
    // phpBB checks the browser (browser_check): onLogout() forwards the User-Agent of the logout request
    private const string USER_AGENT = 'phpunit LogoutKillsPhpBBSessionTest';

    private ?string $sessionId  = null;
    private ?string $rawKey     = null;
    private ?int $keyOnlyUserId = null;
    private ?string $guestSessionId = null;


    public function testSameOriginLogoutKillsThePhpBBSessionAndItsKey() : void
    {
        $logoutUrl = $this->reachableLogoutUrlOrSkip();
        $userId = User::ID_TESTER;

        $this->forgeRememberMeLogin($userId);
        $this->assertSame([1, 1], $this->countForgedRows($userId), 'The forged phpBB login was not written');

        $basename = phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB;
        $response = $this->postLogout($logoutUrl, "{$basename}u=$userId; {$basename}sid={$this->sessionId}; {$basename}k={$this->rawKey}");

        $this->assertSame([0, 0], $this->countForgedRows($userId),
            "The logout left phpBB's session row and/or its \"remember me\" key in place [sessions, keys]: " .
            'phpBBCookiesAuthenticator::onLogout() no longer runs on LogoutEvent, or /ajax/logout/ failed (security-audit #15)'
        );

        $arrSetCookies = $response->getHeaders(false)['set-cookie'] ?? [];
        foreach(['u', 'sid', 'k'] as $name) {

            $arrDeletions =
                array_filter(
                    $arrSetCookies,
                    fn(string $header) =>
                        str_starts_with($header, "$basename$name=deleted;") &&
                        preg_match('/;\s*path=\/\s*(;|$)/i', $header)
                );

            $this->assertNotEmpty($arrDeletions, "The logout response doesn't expire the $basename$name cookie on path=/");
        }
    }


    /**
     * A "remember me" login whose session phpBB's garbage collection has deleted still logs in on the site
     * (UserRepository::findOneByUserIdAndAutologinKey()), so its logout must delete the key too. phpBB, at
     * /ajax/logout/, first makes a new session from the key and gives it a new key (set_login_key()), then kills
     * both: the rows are counted by user, since the key's id changes on the way
     */
    public function testLogoutKillsAKeyWhoseSessionIsGone() : void
    {
        $logoutUrl = $this->reachableLogoutUrlOrSkip();
        [$userId, $rawKey] = $this->forgeKeyOnlyLogin();

        $basename = phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB;
        $staleSessionId = bin2hex(random_bytes(16));
        $this->postLogout($logoutUrl, "{$basename}u=$userId; {$basename}sid=$staleSessionId; {$basename}k=$rawKey");

        $this->assertSame([0, 0], $this->countRowsOfUser($userId),
            'The logout of a "remember me" login whose session was gone left a session and/or a key [sessions, keys]');
    }


    // {b} the cookies' basename, {u} the user ID, {k} their key, {dead} an id no session has, {guest} a guest's live session
    public static function cookiesPhpBBReadsItsOwnWayProvider() : array
    {
        return [
            // phpBB continues the session the "sid" names and never looks at the key: for it, the visitor is that guest
            'the "sid" of a guest\'s live session'  => ['{b}u={u}; {b}sid={guest}; {b}k={k}'],
            // phpBB casts "u" to an int, 0 with a NUL in front; the site trims it and reads the ID
            'a NUL before the user ID'              => ['{b}u=%00{u}; {b}sid={dead}; {b}k={k}'],
            // phpBB's input filter empties a string that isn't UTF-8, and drops a BOM: no "sid" for it, so no key either
            'a "sid" that is not UTF-8'             => ['{b}u={u}; {b}sid=%FF; {b}k={k}'],
            'a "sid" made of a BOM'                 => ['{b}u={u}; {b}sid=%EF%BB%BF; {b}k={k}'],
        ];
    }


    /**
     * Finding #49: cookies the site takes for a "remember me" login and phpBB doesn't. The first call to /ajax/logout/,
     * with the browser's cookies, kills nothing; the key must be gone all the same
     */
    #[DataProvider('cookiesPhpBBReadsItsOwnWayProvider')]
    public function testLogoutKillsAKeyPhpBBDoesntFindInTheCookies(string $cookiesTemplate) : void
    {
        $logoutUrl = $this->reachableLogoutUrlOrSkip();
        [$userId, $rawKey] = $this->forgeKeyOnlyLogin();

        $cookieHeader = strtr($cookiesTemplate, [
            '{b}'       => phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB,
            '{u}'       => (string)$userId,
            '{k}'       => $rawKey,
            '{dead}'    => bin2hex(random_bytes(16)),
            '{guest}'   => str_contains($cookiesTemplate, '{guest}') ? $this->forgeGuestSession() : '',
        ]);

        // the premise: the site takes these cookies for a login. The day it no longer does, its logout has nothing to
        // end with them, and the case has to go
        $this->assertTrue($this->siteSeesALogin($cookieHeader),
            'The site no longer takes these cookies for a "remember me" login: this case guards nothing');

        $this->postLogout($logoutUrl, $cookieHeader);

        $this->assertSame([0, 0], $this->countRowsOfUser($userId),
            "The site's logout left the \"remember me\" key it had logged in with [sessions, keys]: phpBB doesn't find " .
            "that login in these cookies, and the second call to /ajax/logout/, with the cookies the site makes, " .
            "didn't run or didn't work (security-audit #49)");
    }


    //<editor-fold defaultstate="collapsed" desc="*** 👷 Fixtures: forged phpBB login ***">
    // a "remember me" key, and no session, for the newest active user who has neither: [user ID, raw key]
    private function forgeKeyOnlyLogin() : array
    {
        $conn = $this->getConnection();
        $userId = (int)$conn->fetchOne("
            SELECT users.user_id FROM " . $this->forumTable('users') . " AS users
            WHERE
                users.user_type = 0 AND users.user_id <> ? AND
                NOT EXISTS(SELECT 1 FROM " . $this->forumTable('sessions_keys') . " AS k WHERE k.user_id = users.user_id) AND
                NOT EXISTS(SELECT 1 FROM " . $this->forumTable('sessions') . " AS s WHERE s.session_user_id = users.user_id)
            ORDER BY users.user_id DESC LIMIT 1
        ", [User::ID_TESTER]);

        $this->assertGreaterThan(0, $userId, 'The forum has no active user without sessions and keys');
        $this->keyOnlyUserId = $userId;

        $rawKey = 'tli-test-logout-key-only-' . bin2hex(random_bytes(8));
        $conn->executeStatement(
            "INSERT INTO " . $this->forumTable('sessions_keys') . " (key_id, user_id, last_ip, last_login)
            VALUES (MD5(?), ?, '127.0.0.1', UNIX_TIMESTAMP())",
            [$rawKey, $userId]
        );

        $this->assertSame([0, 1], $this->countRowsOfUser($userId), 'The forged "remember me" key was not written');

        return [$userId, $rawKey];
    }


    // a live session of phpBB's guest (user 1, ANONYMOUS), like the one the forum gives whoever opens a page without
    // logging in. session_ip and session_browser as in forgeRememberMeLogin()
    private function forgeGuestSession() : string
    {
        $this->guestSessionId = bin2hex(random_bytes(16));

        $this->getConnection()->executeStatement(
            "INSERT INTO " . $this->forumTable('sessions') . "
                (session_id, session_user_id, session_last_visit, session_start, session_time,
                 session_ip, session_browser, session_forwarded_for, session_page, session_autologin)
            VALUES (?, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), '127.0.0.1', ?, '', 'index.php', 0)",
            [$this->guestSessionId, self::USER_AGENT]
        );

        return $this->guestSessionId;
    }


    // whether the userbar the site builds for these cookies, through nginx like the logout, is a logged-in user's
    private function siteSeesALogin(string $cookieHeader) : bool
    {
        $html =
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 20, 'max_redirects' => 0])
                ->request('POST', $this->generateUrl('app_ajax_userbar'), [
                    'headers' => [
                        'Cookie'        => $cookieHeader,
                        'User-Agent'    => self::USER_AGENT,
                    ],
                    'body' => ['originUrl' => $this->generateUrl()],
                ])
                ->getContent();

        return new Crawler($html)->filter('#tli-userbar.user-logged')->count() === 1;
    }


    private function postLogout(string $logoutUrl, string $cookieHeader) : ResponseInterface
    {
        $response =
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 20, 'max_redirects' => 0])
                ->request('POST', $logoutUrl, [
                    'headers' => [
                        'Cookie'        => $cookieHeader,
                        'Origin'        => rtrim($this->generateUrl(), '/'),
                        'User-Agent'    => self::USER_AGENT,
                    ],
                    'body' => [
                        '_csrf_token' => static::getService(CsrfTokenManagerInterface::class)->getToken('logout')->getValue()
                    ],
                ]);

        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode(),
            'The same-origin POST to /logout was not accepted (expected the 302 to the logout target)');

        return $response;
    }


    // all the session rows of the user, then all their key rows
    private function countRowsOfUser(int $userId) : array
    {
        $conn = $this->getConnection();

        return [
            (int)$conn->fetchOne("SELECT COUNT(1) FROM " . $this->forumTable('sessions') . " WHERE session_user_id = ?", [$userId]),
            (int)$conn->fetchOne("SELECT COUNT(1) FROM " . $this->forumTable('sessions_keys') . " WHERE user_id = ?", [$userId]),
        ];
    }


    /**
     * The rows phpBB's session_begin() reads (the site reads only the key: UserRepository::findOneByUserIdAndAutologinKey()). session_ip is the loopback
     * address the special page is called from, session_browser the User-Agent onLogout() forwards
     */
    private function forgeRememberMeLogin(int $userId) : void
    {
        $this->sessionId    = bin2hex(random_bytes(16));
        $this->rawKey       = 'tli-test-logout-kills-' . bin2hex(random_bytes(8));

        $this->getConnection()->executeStatement(
            "INSERT INTO " . $this->forumTable('sessions') . "
                (session_id, session_user_id, session_last_visit, session_start, session_time,
                 session_ip, session_browser, session_forwarded_for, session_page, session_autologin)
            VALUES (?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), '127.0.0.1', ?, '', 'index.php', 1)",
            [$this->sessionId, $userId, self::USER_AGENT]
        );

        $this->getConnection()->executeStatement(
            "INSERT INTO " . $this->forumTable('sessions_keys') . " (key_id, user_id, last_ip, last_login)
            VALUES (MD5(?), ?, '127.0.0.1', UNIX_TIMESTAMP())",
            [$this->rawKey, $userId]
        );
    }


    // the forged session rows, then the forged key rows
    private function countForgedRows(int $userId) : array
    {
        $conn = $this->getConnection();

        return [
            (int)$conn->fetchOne(
                "SELECT COUNT(1) FROM " . $this->forumTable('sessions') . " WHERE session_id = ? AND session_user_id = ?",
                [$this->sessionId, $userId]
            ),
            (int)$conn->fetchOne(
                "SELECT COUNT(1) FROM " . $this->forumTable('sessions_keys') . " WHERE key_id = MD5(?) AND user_id = ?",
                [$this->rawKey, $userId]
            ),
        ];
    }


    #[\Override]
    protected function tearDown() : void
    {
        // a failed run leaves its rows: they're a valid login for the tester account until they expire
        if( $this->sessionId !== null ) {

            $conn = $this->getConnection();
            $conn->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions') . " WHERE session_id = ?", [$this->sessionId]
            );
            $conn->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions_keys') . " WHERE key_id = MD5(?)", [$this->rawKey]
            );
        }

        if( $this->guestSessionId !== null ) {
            $this->getConnection()->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions') . " WHERE session_id = ?", [$this->guestSessionId]
            );
        }

        // the user had neither when the test picked them
        if( $this->keyOnlyUserId !== null ) {

            $conn = $this->getConnection();
            $conn->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions') . " WHERE session_user_id = ?", [$this->keyOnlyUserId]
            );
            $conn->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions_keys') . " WHERE user_id = ?", [$this->keyOnlyUserId]
            );
        }

        parent::tearDown();
    }


    private function reachableLogoutUrlOrSkip() : string
    {
        $homeUrl = $this->generateUrl();

        try {
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 10, 'max_redirects' => 0])
                ->request('HEAD', $homeUrl)->getStatusCode();

        } catch(\Throwable $ex) {
            $this->markTestSkipped("$homeUrl doesn't answer from this host (" . $ex->getMessage() . '): skipping the logout guard');
        }

        return $this->generateUrl('_logout_tli_phpbb_cookies');
    }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }


    private function forumTable(string $tableName) : string
    {
        return $_ENV["APP_FORUM_DB_NAME"] . ".phpbb_" . $tableName;
    }
    //</editor-fold>
}
