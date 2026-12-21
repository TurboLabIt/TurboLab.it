<?php
namespace App\Tests\Forum;

use App\Repository\PhpBB\UserRepository;
use App\Security\phpBBCookiesAuthenticator;
use App\Service\User;
use App\Tests\BaseT;
use Doctrine\DBAL\Connection;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;


/**
 * A "remember me" login is the user ID and the autologin key, as for phpBB (session_create()): the "sid" cookie can
 * point to a session phpBB has already deleted. Its session_gc() (hourly) deletes every session idle longer than
 * session_length (a day on TLI), autologin ones included, and only phpBB's pages refresh a session: the site took
 * for anonymous whoever had opened no forum page for a day, until a forum page made a new session from the key
 */
class RememberMeLoginTest extends BaseT
{
    private array $arrRawKeys = [];


    public function testAKeyWhoseSessionIsGoneStillLogsIn() : void
    {
        $rawKey = $this->forgeAutologinKey(User::ID_TESTER);

        // no phpbb_sessions row has this id: phpBB's garbage collection deleted it
        $crawler = $this->requestUserbar(User::ID_TESTER, $rawKey, bin2hex(random_bytes(16)));
        $this->assertLoggedInAs(User::ID_TESTER, $crawler);
    }


    public function testAKeyWithoutTheSessionCookieLogsIn() : void
    {
        $rawKey = $this->forgeAutologinKey(User::ID_TESTER);

        $crawler = $this->requestUserbar(User::ID_TESTER, $rawKey, null);
        $this->assertLoggedInAs(User::ID_TESTER, $crawler);
    }


    public function testTheKeyOfAnotherUserDoesntLogIn() : void
    {
        // without the session, the user ID is what binds the key: it must be the key's own
        $rawKey = $this->forgeAutologinKey(User::ID_TESTER);

        $crawler = $this->requestUserbar(User::ID_DEFAULT_ADMIN, $rawKey, bin2hex(random_bytes(16)));
        $this->assertAnonymous($crawler);
    }


    public function testADeletedKeyDoesntLogIn() : void
    {
        // a logout, from the forum (session_kill()) or from the site, deletes the key
        $rawKey = $this->forgeAutologinKey(User::ID_TESTER);
        $this->getConnection()->executeStatement(
            "DELETE FROM " . $this->forumTable('sessions_keys') . " WHERE key_id = MD5(?)", [$rawKey]
        );

        $crawler = $this->requestUserbar(User::ID_TESTER, $rawKey, bin2hex(random_bytes(16)));
        $this->assertAnonymous($crawler);
    }


    public function testTheKeyFollowsTheBoardSettings() : void
    {
        $rawKey = $this->forgeAutologinKey(User::ID_TESTER, 20);

        $this->assertSame(User::ID_TESTER,
            $this->repositoryWithConfig(true, 0)->findOneByUserIdAndAutologinKey(User::ID_TESTER, $rawKey)?->getId());

        $this->assertNull(
            $this->repositoryWithConfig(false, 0)->findOneByUserIdAndAutologinKey(User::ID_TESTER, $rawKey),
            'A board that doesn\'t allow "remember me" (allow_autologin = 0) must not log anyone in with a key');

        $this->assertSame(User::ID_TESTER,
            $this->repositoryWithConfig(true, 21)->findOneByUserIdAndAutologinKey(User::ID_TESTER, $rawKey)?->getId());

        $this->assertNull(
            $this->repositoryWithConfig(true, 19)->findOneByUserIdAndAutologinKey(User::ID_TESTER, $rawKey),
            'A key last used before max_autologin_time (days) must not log in');
    }


    //<editor-fold defaultstate="collapsed" desc="*** 👷 Fixtures and helpers ***">
    // the row phpBB's set_login_key() writes: the md5 of the raw key that goes in the "k" cookie
    private function forgeAutologinKey(int $userId, int $lastLoginDaysAgo = 0) : string
    {
        $rawKey = 'tli-test-remember-me-' . bin2hex(random_bytes(8));
        $this->arrRawKeys[] = $rawKey;

        $this->getConnection()->executeStatement(
            "INSERT INTO " . $this->forumTable('sessions_keys') . " (key_id, user_id, last_ip, last_login)
            VALUES (MD5(?), ?, '127.0.0.1', UNIX_TIMESTAMP() - ?)",
            [$rawKey, $userId, $lastLoginDaysAgo * 86400]
        );

        return $rawKey;
    }


    private function requestUserbar(int $userId, string $rawKey, ?string $sessionId) : Crawler
    {
        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');

        $cookieBasename = phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB;
        $cookieJar      = static::$client->getCookieJar();
        $cookieJar->set( new Cookie($cookieBasename . 'u', (string)$userId) );
        $cookieJar->set( new Cookie($cookieBasename . 'k', $rawKey) );

        if( $sessionId !== null ) {
            $cookieJar->set( new Cookie($cookieBasename . 'sid', $sessionId) );
        }

        $crawler =
            static::$client->request('POST', '/ajax/userbar', ['originUrl' => 'https://' . $_ENV["APP_SITE_DOMAIN"] . '/']);

        $this->assertResponseIsSuccessful();
        return $crawler;
    }


    private function assertLoggedInAs(int $userId, Crawler $crawler) : void
    {
        $this->assertCount(0, $crawler->filter('#tli-userbar.user-anonymous'), 'The userbar is the anonymous one');
        $this->assertSame(static::getUser($userId)->getUsername() . '!', $crawler->filter('#tli-userbar strong')->text());
    }


    private function assertAnonymous(Crawler $crawler) : void
    {
        $this->assertCount(1, $crawler->filter('#tli-userbar.user-anonymous'), 'The userbar is not the anonymous one');
    }


    // a repository of its own, so the board settings it is given stay out of the container's
    private function repositoryWithConfig(bool $allowAutologin, int $maxAutologinDays) : UserRepository
    {
        $repository = new UserRepository(static::getService('doctrine'), $_ENV["APP_FORUM_DB_NAME"]);

        new \ReflectionProperty(UserRepository::class, 'arrPhpBBSessionConfig')
            ->setValue($repository, [
                'session_length'        => 86400,
                'max_autologin_time'    => $maxAutologinDays,
                'allow_autologin'       => $allowAutologin,
            ]);

        return $repository;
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
