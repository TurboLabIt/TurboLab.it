<?php
namespace App\Tests\Smoke;

use App\Enum\ImageBuildFormat;
use App\Enum\ImageSize;
use App\Service\Cms\Image;
use App\Tests\BaseT;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\ResponseInterface;


class FileTest extends BaseT
{
    // 👀 https://turbolab.it/scarica/230
    const int ID_ACCENTED_NAME = 230;

    // RFC 6266: "filename" in ASCII, then "filename*" with the name as it is
    const string ACCENTED_NAME_DISPOSITION =
        'attachment; filename="Sblocca funzionalita Microsoft Edge in Windows Defender Application Guard.zip"; ' .
        "filename*=utf-8''Sblocca%20funzionalit%C3%A0%20Microsoft%20Edge%20in%20Windows%20Defender%20Application%20Guard.zip";


    public static function localFileToTestProvider() : Generator
    {
        yield from [
            // 👀 https://turbolab.it/scarica/1
            [
                "id"            => 1,
                "contentType"   => "application/zip",
                "disposition"   => 'attachment; filename="Windows Bootable DVD Generator.zip"'
            ],
            // 👀 https://turbolab.it/scarica/362
            [
                "id"            => 362,
                "contentType"   => "text/x-msdos-batch; charset=UTF-8",
                "disposition"   => 'attachment; filename="Batch configurazione macOS in VirtualBox.bat"'
            ],
            // 👀 https://turbolab.it/scarica/400
            [
                "id"            => 400,
                "contentType"   => "application/zip",
                "disposition"   => 'attachment; filename="Estensioni video HEVC (appx 64 bit).appx"'
            ],
            [
                "id"            => self::ID_ACCENTED_NAME,
                "contentType"   => "application/zip",
                "disposition"   => self::ACCENTED_NAME_DISPOSITION
            ],
        ];
    }


    #[DataProvider('localFileToTestProvider')]
    public function testLocalFiles(int $id, string $contentType, string $disposition) : void
    {
        $file = static::getFile($id);

        $url = $file->getUrl();
        $this->assertStringEndsWith('/scarica/' . $id, $url);

        $file = $this->fetchHtml($url, Request::METHOD_GET, false);
        $this->assertNotEmpty($file);
        $this->assertResponseHeaderSame('content-type', $contentType);
        $this->assertResponseHeaderSame('content-disposition', $disposition);
        $this->assertResponseHeaderSame('x-robots-tag', 'noindex');
    }


    public function testExternalFile() : void
    {
        // 👀 https://turbolab.it/scarica/18
        $file = static::getFile();
        $this->assertFalse( $file->isLocal() );

        $this->browse( $file->getUrl() );
        $this->assertResponseRedirects($file->getExternalDownloadUrl(), Response::HTTP_FOUND);
        $this->assertResponseHeaderSame('x-robots-tag', 'noindex');
    }


    // the test kernel can't use X-Sendfile: through nginx, the header comes from the other branch of FileController
    public function testAccentedNameThroughNginx() : void
    {
        $url = static::getFile(self::ID_ACCENTED_NAME)->getUrl();
        $arrHeaders = $this->getHeadersThroughNginx($url);

        $this->assertArrayHasKey('x-tli-xsent', $arrHeaders, "Not served through X-Sendfile: $url");
        $this->assertSame([self::ACCENTED_NAME_DISPOSITION], $arrHeaders['content-disposition'], "Failing URL: $url");
    }


    // X-Accel-Redirect drops the app's X-Robots-Tag, and the X-Sendfile location sends it again: a Download keeps its
    // noindex, an image built and sent the same way gets none (Google Images)
    public function testXSendfileKeepsTheNoindexOfDownloadsOnly() : void
    {
        $url = static::getFile(self::ID_ACCENTED_NAME)->getUrl();
        $arrHeaders = $this->getHeadersThroughNginx($url);
        $this->assertArrayHasKey('x-tli-xsent', $arrHeaders, "Not served through X-Sendfile: $url");
        $this->assertSame(['noindex'], $arrHeaders['x-robots-tag'] ?? [], "Failing URL: $url");

        // a build no other test asks for, removed first: from the cache, nginx would serve it on its own
        $image = static::getFactory()->createImage()->load(Image::ID_DEFAULT_SPOTLIGHT);
        $builtFilePath =
            new ReflectionMethod(Image::class, 'getBuiltFilePath')
                ->invoke($image, ImageSize::MIN, false, ImageBuildFormat::PNG);

        if( file_exists($builtFilePath) ) {
            unlink($builtFilePath);
        }

        $url = $image->getMetaUrl(ImageSize::MIN);
        $arrHeaders = $this->getHeadersThroughNginx($url);
        $this->assertArrayHasKey('x-tli-xsent', $arrHeaders, "Not built and sent through X-Sendfile: $url");
        $this->assertArrayNotHasKey('x-robots-tag', $arrHeaders, "Failing URL: $url");
        $this->assertSame(['max-age=31536000'], $arrHeaders['cache-control'] ?? [], "Failing URL: $url");
    }


    // "Sostituisci" changes the file, not its address: a browser that keeps it must ask every time whether it has changed
    public function testAReplacedDownloadReachesWhoHasTheOldOne() : void
    {
        $file = static::getFile(self::ID_ACCENTED_NAME);
        $url = $file->getUrl();
        $arrHeaders = $this->getHeadersThroughNginx($url);
        $this->assertArrayHasKey('x-tli-xsent', $arrHeaders, "Not served through X-Sendfile: $url");
        $this->assertSame(['no-cache'], $arrHeaders['cache-control'] ?? [], "Failing URL: $url");

        // not changed: it isn't sent again
        $response = $this->requestThroughNginx($url, ['If-None-Match' => $arrHeaders['etag'][0]]);
        $this->assertSame(Response::HTTP_NOT_MODIFIED, $response->getStatusCode(), "Failing URL: $url");

        // the nginx location that says so is reachable only through /scarica/, where the permissions are checked
        $url = $this->generateUrl() . ltrim($file->getXSendPath(), '/');
        $response = $this->requestThroughNginx($url);
        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), "Failing URL: $url");
    }


    protected function getHeadersThroughNginx(string $url) : array
    {
        return $this->requestThroughNginx($url)->getHeaders();
    }


    protected function requestThroughNginx(string $url, array $arrRequestHeaders = []) : ResponseInterface
    {
        return
            HttpClient::create([
                'max_redirects' => 0,
                'verify_peer'   => false,
                'verify_host'   => false
            ])->request('GET', $url, ['headers' => $arrRequestHeaders]);
    }


    public function test404() : void
    {
        // 👀 https://turbolab.it/scarica/9999
        $this->expect404('/scarica/9999');
    }
}
