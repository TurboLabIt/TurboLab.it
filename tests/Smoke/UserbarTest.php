<?php
namespace App\Tests\Smoke;

use App\Tests\BaseT;
use Symfony\Component\HttpFoundation\Response;


class UserbarTest extends BaseT
{
    public function testTheUserbarLoadsForAPageOfTheSite() : void
    {
        $userbarUrl = $this->generateUrl('app_ajax_userbar');
        static::$client->request('POST', $userbarUrl, ['originUrl' => $this->generateUrl()]);

        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());
        $this->assertStringContainsString('id="tli-userbar"', (string)static::$client->getResponse()->getContent());
    }


    public function testAForeignOriginIsABadRequest() : void
    {
        // the browser always sends the address of the page it is on (assets/js/userbar.js): another one is a
        // hand-made request, the client's fault, not a server error
        $userbarUrl = $this->generateUrl('app_ajax_userbar');
        static::$client->request('POST', $userbarUrl, ['originUrl' => 'https://example.com/']);

        $this->assertSame(Response::HTTP_BAD_REQUEST, static::$client->getResponse()->getStatusCode());
    }
}
