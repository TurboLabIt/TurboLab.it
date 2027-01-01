<?php
namespace App\Tests\Smoke;

use App\Service\Cms\Tag;
use App\Tests\BaseT;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use SimpleXMLElement;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;


class SearchTest extends BaseT
{
    #[TestWith(['/cerca/?query=windows', '/cerca/windows'])]
    #[TestWith(['/cerca?query=windows', '/cerca/windows'])]
    public function testLegacyRedirect(string $origin, string $expected) : void { $this->expectRedirect($origin, $expected); }


    public static function searchProvider() : Generator
    {
        yield from [
            ['/cerca/windows 11 iso', 'Scaricare Windows 11 DVD/ISO'],
            ['/cerca/windows su usb', 'installare Windows 11 o Windows 10 su chiavetta USB'],
            ['/cerca/siti torrent', 'Siti BitTorrent italiani'],
            ['/cerca/flex', 'installare ChromeOS Flex']
        ];
    }


    #[DataProvider('searchProvider')]
    public function testSearchPage(string $urlToFetch, string $mustContain) : void
    {
        $this->fetchDomNode($urlToFetch);
    }



    #[DataProvider('searchProvider')]
    public function testSearchAjax(string $urlToFetch, string $mustContain) : void
    {
        $ajaxUrlToFetch = str_ireplace('/cerca/', '/cerca/ajax/serp/', $urlToFetch);
        $crawler = $this->fetchDomNode($ajaxUrlToFetch, '.card.article-card');
        $count   = $crawler->count();
        $this->assertGreaterThanOrEqual(4, $count);

        $html = $this->fetchHtml($ajaxUrlToFetch, Request::METHOD_GET, false);
        $this->assertStringContainsString($mustContain, $html, "Failing URL: $urlToFetch");
        $this->assertStringNotContainsStringIgnoringCase('Nessun risultato', $html, "Failing URL: $urlToFetch");
    }


    public function testNoResults() : void
    {
        $urlToFetch = '/cerca/ajax/serp/' . uniqid() . uniqid();

        $this->assertCount(1, $this->fetchDomNode($urlToFetch, '.alert.alert-warning'));

        $html = $this->fetchHtml($urlToFetch, Request::METHOD_GET, false);
        $this->assertStringContainsString('Nessun risultato', $html, "Failing URL: $urlToFetch");
    }


    /**
     * The term travels in the path, so it can look like one of the files nginx denies by regex location (#140).
     * Real HTTP: the test kernel never sees `location ^~ /cerca/` in config/custom/nginx.conf
     */
    public static function fileLookingTermProvider() : Generator
    {
        $arrEndpoints   = ['/cerca/', '/cerca/ajax/serp/', '/cerca/ajax/forum/', '/cerca/ajax/link-article/', '/cerca/ajax/link-file/'];
        $arrTerms       = ['Windowsupdate.log', 'setup.php', 'GeoLite2-City.mmdb', '.NET Framework', 'cartella/.nascosta'];

        foreach($arrEndpoints as $endpoint) {
            foreach($arrTerms as $term) {
                yield [$endpoint . rawurlencode($term), $endpoint === '/cerca/ajax/link-file/'];
            }
        }
    }


    #[DataProvider('fileLookingTermProvider')]
    public function testFileLookingTermReachesSymfony(string $urlToFetch, bool $wantsLogin) : void
    {
        $url = $this->generateUrl() . ltrim($urlToFetch, '/');

        $httpClient =
            HttpClient::create([
                'max_redirects' => 0,
                'verify_peer'   => false,
                'verify_host'   => false
            ]);

        $response = $httpClient->request('GET', $url);

        // nginx would refuse the term with a 403 too: the message tells that the answer is ours
        if($wantsLogin) {

            $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), "Failing URL: $url");
            $this->assertStringContainsString('devi eseguire login', $response->getContent(false), "Failing URL: $url");
            return;
        }

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), "Failing URL: $url");
    }


    public static function mainPagesProvider() : Generator
    {
        $articleUrl = static::getArticle()->getUrl();
        $tagUrl     = static::getTag(Tag::ID_WINDOWS)->getUrl();

        yield from [['/'], [$articleUrl], [$tagUrl]];
    }


    #[DataProvider('mainPagesProvider')]
    public function testOpenSearchXmlAutodiscovery(string $url) : void
    {
        $html       = $this->fetchHtml($url);
        $pattern    = '/<link\s+rel="search"\s+type="application\/opensearchdescription\+xml"[^>]+href="([^"]+)"/';
        $arrMatches = [];
        preg_match($pattern, $html, $arrMatches);
        $this->assertNotEmpty($arrMatches, "Autodiscovery HTML tag not found! Failing URL: $url");
        $openSearchXmlUrl = $arrMatches[1];
        $this->assertStringContainsString('/open-search.xml', $openSearchXmlUrl);
        $openSearchXmlUrl = $this->generateUrl() . ltrim($openSearchXmlUrl, '/');

        $httpClient =
            HttpClient::create([
                'max_redirects' => 0,
                'verify_peer'   => false,
                'verify_host'   => false
            ]);

        $response = $httpClient->request('GET', $openSearchXmlUrl);
        $httpStatusCode = $response->getStatusCode();
        $this->assertSame(Response::HTTP_OK, $httpStatusCode);

        $txtXml = $response->getContent();
        $this->assertStringContainsString('/cerca/{searchTerms}', $txtXml);

        $oXml = simplexml_load_string($txtXml);
        $this->assertInstanceOf(SimpleXMLElement::class, $oXml);
        $searchUrl = (string)$oXml->Url["template"];
        $this->assertStringContainsString('/cerca/{searchTerms}', $searchUrl);
    }
}
