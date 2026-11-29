<?php
namespace App\Tests\Editor;

use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\HeaderUtils;


/**
 * The name a local Download is saved with: its title + ".format", accents included, sent as RFC 6266 asks:
 * "filename*" (UTF-8, percent-encoded) for the browsers, "filename" in ASCII for the clients that can't read it.
 * The name used to go out as raw UTF-8 bytes inside filename="…", which a header can't carry reliably.
 * The ASCII name must never be empty and never make HeaderUtils::makeDisposition() throw, or the download is a 500:
 * Symfony String's ascii() returns "" when ICU fails on the string, and "?" for the letters it can't spell.
 *
 * @see \App\Service\Cms\File::getUserPerceivedFileNameAscii()
 * @see \App\Controller\FileController::xSendFile()
 */
class FileDownloadNameTest extends BaseT
{
    // never saved: only the fallback to the name on disk, "{id}.{format}", reads it
    const int FIXTURE_ID = 4321;


    public static function nameProvider() : array
    {
        return [
            'accent, no quotes needed'  => [
                'Test_Velocità_dns', 'ps1', 'Test_Velocità_dns.ps1', 'Test_Velocita_dns.ps1',
                "attachment; filename=Test_Velocita_dns.ps1; filename*=utf-8''Test_Velocit%C3%A0_dns.ps1"
            ],
            'plain ASCII, alone'        => ['Setup', 'exe', 'Setup.exe', 'Setup.exe', 'attachment; filename=Setup.exe'],
            'symbols of the title'      => [
                "Perché l'app “è” sicura?", 'zip', 'Perché l app è sicura.zip', 'Perche l app e sicura.zip',
                "attachment; filename=\"Perche l app e sicura.zip\"; filename*=utf-8''Perch%C3%A9%20l%20app%20%C3%A8%20sicura.zip"
            ],
            'ligatures and ß'           => [
                'Ærø Straße œuvre', 'pdf', 'Ærø Straße œuvre.pdf', 'AEro Strasse oeuvre.pdf',
                "attachment; filename=\"AEro Strasse oeuvre.pdf\"; filename*=utf-8''%C3%86r%C3%B8%20Stra%C3%9Fe%20%C5%93uvre.pdf"
            ],
            'another script'            => [
                'Тест', 'zip', 'Тест.zip', 'Test.zip', "attachment; filename=Test.zip; filename*=utf-8''%D0%A2%D0%B5%D1%81%D1%82.zip"
            ],
            'non-breaking space'        => [
                "Velocità\u{00A0}DNS", 'ps1', "Velocità\u{00A0}DNS.ps1", 'Velocita DNS.ps1',
                "attachment; filename=\"Velocita DNS.ps1\"; filename*=utf-8''Velocit%C3%A0%C2%A0DNS.ps1"
            ],
            'line separator'            => [
                "Linea\u{2028}nuova", 'sh', "Linea\u{2028}nuova.sh", 'Linea nuova.sh',
                "attachment; filename=\"Linea nuova.sh\"; filename*=utf-8''Linea%E2%80%A8nuova.sh"
            ],
            'quotes and tags'           => [
                '&lt;script&gt;alert(1)&lt;/script&gt; &amp; "x"', 'txt', 'script alert(1) script x.txt',
                'script alert(1) script x.txt', 'attachment; filename="script alert(1) script x.txt"'
            ],
            // ICU fails on an ideograph it doesn't know before a kana repeat mark, and ascii() returns ""
            'nothing from ascii()'      => [
                "\u{313A7}\u{309E}", 'zip', "\u{313A7}\u{309E}.zip", self::FIXTURE_ID . '.zip',
                "attachment; filename=" . self::FIXTURE_ID . ".zip; filename*=utf-8''%F0%B1%8E%A7%E3%82%9E.zip"
            ],
            'no letter in the title'    => [
                '★★★', 'zip', '.zip', self::FIXTURE_ID . '.zip',
                "attachment; filename=" . self::FIXTURE_ID . ".zip; filename*=utf-8''.zip"
            ],
        ];
    }


    #[DataProvider('nameProvider')]
    public function testDownloadName(string $title, string $format, string $name, string $asciiName, string $disposition) : void
    {
        $file = static::getFactory()->createFile();
        $file->getEntity()
            ->setId(self::FIXTURE_ID)
            ->setTitle($title)
            ->setFormat($format);

        $this->assertSame($name, $file->getUserPerceivedFileName(), "The name as it is");
        $this->assertSame($asciiName, $file->getUserPerceivedFileNameAscii(), "The name in ASCII");

        // what FileController sends
        $header =
            HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT, $file->getUserPerceivedFileName(), $file->getUserPerceivedFileNameAscii()
            );

        $this->assertSame($disposition, $header);
        $this->assertMatchesRegularExpression('/^[\x20-\x7e]+$/D', $header, "A header carries ASCII only");
    }
}
