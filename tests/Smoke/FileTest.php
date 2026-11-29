<?php
namespace App\Tests\Smoke;

use App\Tests\BaseT;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;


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
    }


    // the test kernel can't use X-Sendfile: through nginx, the header comes from the other branch of FileController
    public function testAccentedNameThroughNginx() : void
    {
        $url = static::getFile(self::ID_ACCENTED_NAME)->getUrl();

        $response =
            HttpClient::create([
                'max_redirects' => 0,
                'verify_peer'   => false,
                'verify_host'   => false
            ])->request('GET', $url);

        $arrHeaders = $response->getHeaders();

        $this->assertArrayHasKey('x-tli-xsent', $arrHeaders, "Not served through X-Sendfile: $url");
        $this->assertSame([self::ACCENTED_NAME_DISPOSITION], $arrHeaders['content-disposition'], "Failing URL: $url");
    }


    public function test404() : void
    {
        // 👀 https://turbolab.it/scarica/9999
        $this->expect404('/scarica/9999');
    }
}
