<?php
namespace App\Tests\Forum;

use App\Tests\BaseT;
use Doctrine\DBAL\Connection;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;


/**
 * The login, as a member does it: username and password in the site's form, then the site and the forum both know who
 * they are. A real browser's requests, through nginx, since the login is a special page that runs phpBB (docs/users.md).
 *
 * The member is the test's own, with a password made on the spot: deleted in tearDown() with all that phpBB wrote of it
 */
class LoginTest extends BaseT
{
    // a browser's: phpBB takes any other client for a bot
    private const string USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0';

    // phpBB's user_type
    private const int ACTIVE        = 0;
    private const int NOT_ACTIVE    = 1;

    private HttpBrowser $browser;
    private ?int $memberId = null;
    private string $username;
    private string $password;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        $this->browser = new HttpBrowser( HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 20]) );
        $this->browser->setServerParameter('HTTP_USER_AGENT', self::USER_AGENT);

        try {
            $this->assertNull( $this->findWhoIsLoggedIn(), 'A new browser is logged in already' );
        } catch(TransportExceptionInterface $ex) {
            $this->markTestSkipped("The site doesn't answer: " . $ex->getMessage());
        }
    }


    public function testTheRightPasswordLogsInOnTheSiteAndOnTheForum() : void
    {
        $this->createMember(self::ACTIVE);

        // without "Ricordami": the login is phpBB's session, and ends with it
        $this->assertSame(Response::HTTP_OK, $this->submitLoginForm($this->password));
        $this->assertLoggedInOnTheSiteAndOnTheForum();

        $this->deleteTheSession();
        $this->assertNull( $this->findWhoIsLoggedIn(), 'Still logged in after the session is gone' );
    }


    public function testRicordamiOutlivesTheSession() : void
    {
        $this->createMember(self::ACTIVE);

        $this->assertSame(Response::HTTP_OK, $this->submitLoginForm($this->password, true));
        $this->assertLoggedInOnTheSiteAndOnTheForum();

        // phpBB deletes the sessions idle for a day: the member comes back after it
        $this->deleteTheSession();
        $this->assertLoggedInOnTheSiteAndOnTheForum();
    }


    public function testAWrongPasswordLogsNobodyInAndTheRightOneStillWorks() : void
    {
        $this->createMember(self::ACTIVE);

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->submitLoginForm($this->password . 'x'));
        $this->assertStringContainsString('Password errata', $this->browser->getResponse()->getContent());
        $this->assertNull( $this->findWhoIsLoggedIn() );

        $this->assertSame(Response::HTTP_OK, $this->submitLoginForm($this->password));
        $this->assertSame($this->username, $this->findWhoIsLoggedIn());
    }


    public function testAnAccountNotActivatedYetIsToldHow() : void
    {
        $this->createMember(self::NOT_ACTIVE);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->submitLoginForm($this->password));
        $this->assertStringContainsString('/forum/ucp.php?mode=resend_act', $this->browser->getResponse()->getContent());
        $this->assertNull( $this->findWhoIsLoggedIn() );
    }


    #[\Override]
    protected function tearDown() : void
    {
        if( $this->memberId !== null ) {

            foreach(['sessions' => 'session_user_id', 'sessions_keys' => 'user_id', 'login_attempts' => 'user_id',
                     'user_group' => 'user_id', 'users' => 'user_id'] as $table => $column) {
                $this->getConnection()->delete($this->getForumTable($table), [$column => $this->memberId]);
            }

            $this->memberId = null;
        }

        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 the member ***">
    private function createMember(int $userType) : void
    {
        $this->username = uniqid('tli-login-');
        $this->password = bin2hex(random_bytes(12));

        $connection     = $this->getConnection();
        $registeredId   = $connection->fetchOne("SELECT group_id FROM " . $this->getForumTable('groups') . " WHERE group_name = 'REGISTERED'");

        $connection->insert($this->getForumTable('users'), [
            'username'              => $this->username,
            'username_clean'        => $this->username,
            'user_password'         => password_hash($this->password, PASSWORD_BCRYPT),
            'user_email'            => $this->username . '@example.com',
            'user_type'             => $userType,
            'group_id'              => $registeredId,
            'user_allow_massemail'  => 0,
            'user_lang'             => 'it',
            'user_permissions'      => '',
            'user_sig'              => ''
        ]);

        $this->memberId = (int)$connection->lastInsertId();
        $connection->insert($this->getForumTable('user_group'), ['group_id' => $registeredId, 'user_id' => $this->memberId, 'user_pending' => 0]);
    }


    private function deleteTheSession() : void
    {
        $deletedNum = $this->getConnection()->delete($this->getForumTable('sessions'), ['session_user_id' => $this->memberId]);
        $this->assertGreaterThan(0, $deletedNum, 'The login opened no session on the forum');
    }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }

    private function getForumTable(string $name) : string { return $_ENV['APP_FORUM_DB_NAME'] . ".phpbb_$name"; }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🔎 the browser ***">
    /** the HTTP status of the answer */
    private function submitLoginForm(string $password, bool $rememberMe = false) : int
    {
        // the fields of templates/user/login-form.html.twig, sent as assets/js/userbar.js does
        $arrFields = ['username' => $this->username, 'password' => $password] + ($rememberMe ? ['remember-me' => 'on'] : []);
        $this->browser->xmlHttpRequest(Request::METHOD_POST, $this->generateUrl() . 'ajax/login/', $arrFields);
        return $this->browser->getResponse()->getStatusCode();
    }


    /** the username the site greets, null for an anonymous visitor */
    private function findWhoIsLoggedIn() : ?string
    {
        $userbar = $this->browser->request(Request::METHOD_POST, $this->generateUrl() . 'ajax/userbar', ['originUrl' => $this->generateUrl()]);
        $this->assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode());

        if( $userbar->filter('#tli-userbar.user-anonymous')->count() > 0 ) {
            return null;
        }

        return rtrim($userbar->filter('#tli-userbar strong')->text(), '!');
    }


    private function assertLoggedInOnTheSiteAndOnTheForum() : void
    {
        $this->assertSame($this->username, $this->findWhoIsLoggedIn(), 'On the site');

        $forum = $this->browser->request(Request::METHOD_GET, $this->generateUrl() . 'forum/');
        $this->assertSame([$this->username], array_unique( $forum->filter('#username_logged_in .username')->extract(['_text']) ), 'On the forum');
    }
    //</editor-fold>
}
