<?php
namespace App\Tests\Smoke;

use App\Service\IndexNow;
use App\Tests\BaseT;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


/**
 * IndexNow (App\Service\IndexNow): ShareOnSocial sends it the articles of each run, in production (ShareOnSocialTest);
 * the engines then read the key at its address, /{key}.txt, which must answer with the key itself. The key comes from
 * the app's secret, so here it's the test environment's, and the box's nginx serves the dev one
 */
class IndexNowTest extends BaseT
{
    private array $arrRequests = [];


    public function testTheKeyFileAnswersWithTheKey() : void
    {
        $indexNow   = $this->buildIndexNow();
        $key        = $indexNow->getKey();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);

        $this->browse( $indexNow->getKeyUrl() );
        $response = static::$client->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame($key, $response->getContent(), "The file must hold the key and nothing else");
        $this->assertSame('text/plain; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'), "A file for the engines, not a result of theirs");

        // any other key of the same shape is just a missing page
        $this->browse( str_replace($key, str_repeat('0', 64), $indexNow->getKeyUrl()) );
        $this->assertSame(Response::HTTP_NOT_FOUND, static::$client->getResponse()->getStatusCode());
    }


    public function testTheKeyFileReachesSymfonyThroughNginx() : void
    {
        // the box's own key comes from its secret, which this environment doesn't share: another key must get the
        // site's 404, from Symfony, and not nginx's (a rule for the files at the root would hide the key from the engines)
        $url = 'https://' . $_ENV["APP_SITE_DOMAIN"] . '/' . str_repeat('0', 64) . '.txt';

        $response =
            HttpClient::create(['max_redirects' => 0, 'verify_peer' => false, 'verify_host' => false])
                ->request('GET', $url);

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), "Failing URL: $url");

        $body = $response->getContent(false);
        $this->assertStringNotContainsString('<center>nginx</center>', $body, "nginx answered $url by itself");
        $this->assertStringContainsStringIgnoringCase('turbolab', $body, "$url must reach Symfony");
    }


    public function testASubmissionIsOneRequestWithTheKeyAndTheAddresses() : void
    {
        $indexNow   = $this->buildIndexNow();
        $base       = $this->generateUrl();
        $arrUrls    = [$base . 'one', $base . 'two', $base . 'one'];

        $this->assertSame(200, $indexNow->submit($arrUrls));

        $this->assertCount(1, $this->arrRequests);
        [$method, $url, $json] = $this->arrRequests[0];
        $this->assertSame('POST', $method);
        $this->assertSame(IndexNow::ENDPOINT, $url);
        $this->assertSame([
            'host'          => parse_url($base, PHP_URL_HOST),
            'key'           => $indexNow->getKey(),
            'keyLocation'   => $indexNow->getKeyUrl(),
            'urlList'       => [$base . 'one', $base . 'two']
        ], $json, "Each address once, with the key and where to find it");
    }


    public function testTheFirstAnswerCanBeAccepted() : void
    {
        // 202: received, with the key still to be checked
        $this->assertSame(202, $this->buildIndexNow(202)->submit([$this->generateUrl()]));
    }


    public function testARefusalThrows() : void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('IndexNow answered 429');
        $this->buildIndexNow(429)->submit([$this->generateUrl()]);
    }


    public function testOnlyTheSiteAddressesAreSent() : void
    {
        $indexNow = $this->buildIndexNow();

        foreach([['https://www.youtube.com/watch?v=tli'], []] as $arrUrls) {

            try {
                $indexNow->submit($arrUrls);
                $this->fail("Submitted: " . json_encode($arrUrls));

            } catch(InvalidArgumentException) {}
        }

        $this->assertSame([], $this->arrRequests, "A request with another host's address would be refused whole (422)");
    }


    private function buildIndexNow(int $status = 200) : IndexNow
    {
        $router = static::getService('router.default');
        if( !$router instanceof UrlGeneratorInterface ) {
            $this->fail("The router can't build the key's address");
        }

        $secret = static::getContainer()->getParameter('kernel.secret');
        $this->assertIsString($secret);

        $httpClient = new MockHttpClient(function(string $method, string $url, array $options) use($status) : MockResponse {

            $this->arrRequests[] = [$method, $url, json_decode((string)$options['body'], true, 512, JSON_THROW_ON_ERROR)];
            return new MockResponse('', ['http_code' => $status]);
        });

        // the app's secret, as the container's own service has it: the key the test kernel serves
        return new IndexNow($httpClient, $router, $secret);
    }
}
