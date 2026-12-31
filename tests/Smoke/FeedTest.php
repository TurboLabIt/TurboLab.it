<?php
namespace App\Tests\Smoke;

use App\Tests\BaseT;
use Dom\XMLDocument;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;


class FeedTest extends BaseT
{
    #[TestWith(['/feed'])]
    #[TestWith(['/feed/nuovi-finiti'])]
    #[TestWith(['/feed/fullfeed'])]
    public function testOpenAllFeeds(string $url) : void
    {
        $errorMessage = "Failing URL: " . $url;
        $xml = $this->fetchHtml($url, Request::METHOD_GET, false);
        $this->assertResponseHeaderSame('content-type', 'application/xml', $errorMessage);

        // createFromString() throws on XML that isn't well-formed: this much is checked also when the W3C isn't there
        $this->assertSame('rss', XMLDocument::createFromString($xml)->documentElement?->localName, $errorMessage);

        // W3C form
        try {
            $response =
                HttpClient::create()->request(Request::METHOD_POST, 'https://validator.w3.org/feed/check.cgi', [
                    'timeout'   => 30,
                    'body'      => [
                        "rawdata"   => $xml,
                        "manual"    => 1
                    ]
                ]);

            $statusCode = $response->getStatusCode();

        } catch(TransportExceptionInterface $ex) { $this->markTestSkipped("The W3C validator doesn't answer: " . $ex->getMessage()); }

        // when their validator is down, it redirects to a status page on another host: that says nothing about our feed
        $finalUrl = $response->getInfo('url');
        if( $statusCode >= Response::HTTP_INTERNAL_SERVER_ERROR || parse_url($finalUrl, PHP_URL_HOST) !== 'validator.w3.org' ) {
            $this->markTestSkipped("The W3C validator is down: ##$statusCode## from $finalUrl");
        }

        $this->assertSame(Response::HTTP_OK, $statusCode, "W3C submit error: ##$statusCode##");

        $responseHtml = $response->getContent();
        $this->assertStringContainsString("Congratulations!", $responseHtml, "W3C didn't congratulate for $url");
        $this->assertStringContainsString("This is a valid RSS feed", $responseHtml, "W3C didn't report a valid RSS feed for $url");
    }
}
