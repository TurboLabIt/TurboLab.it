<?php
namespace App\Tests\Security;

use App\Service\User;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;


/**
 * 🔒 REGRESSION GUARD — docs/security-audit.md finding #50 (RESOLVED 2027-01-01).
 *
 * The two searches behind the editor's "Aggiungi un Download" window answer who is logged in, staff or not, and refuse
 * everybody else with a 403 and a message, the one the window shows when the login has expired.
 */
class LinkFileSearchLoginRequiredTest extends BaseT
{
    private const string RESULT = 'tli-link-file-result';


    #[TestWith(['/cerca/ajax/link-file-latest'])]
    #[TestWith(['/cerca/ajax/link-file/rufus'])]
    #[TestWith(['/cerca/ajax/link-file?query=rufus'])]
    public function testOnlyWhoIsLoggedInGetsTheDownloads(string $url) : void
    {
        $this->browse($url);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $answer = (string)static::$client->getResponse()->getContent();
        $this->assertStringContainsString('devi eseguire login', $answer);
        $this->assertStringNotContainsString(self::RESULT, $answer);

        // the same request, from a plain registered user: anyone registered can write
        foreach([User::ID_TESTER, $this->findRegisteredUserId()] as $userId) {

            $this->loginBrowserAs($userId);
            static::$client->request(Request::METHOD_GET, $url);
            $this->assertResponseIsSuccessful();
            $this->assertStringContainsString(self::RESULT, (string)static::$client->getResponse()->getContent());
        }
    }
}
