<?php
namespace App\Tests\Editor;

use App\Service\Cms\Image;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;


/**
 * Our host however it's written is ours: "www." (www.turbolab.it answers with a 301 to turbolab.it) and capitals
 * included. UrlGenerator::isInternalUrl() compared it as typed, so on save those links stayed as typed instead of
 * becoming placeholders, and those images were removed as external. A lookalike host is still someone else's.
 *
 * @see \App\Service\Cms\UrlGenerator::isInternalUrl()
 * @see \App\Service\HtmlProcessorForStorage::removeExternalImages()
 * @see \App\Service\HtmlProcessorForStorage::internalLinksFromUrlToPlaceholder()
 */
class InternalHostSpellingTest extends BaseT
{
    public static function internalUrlProvider() : array
    {
        return [
            ['https://turbolab.it/1939'],
            ['https://www.turbolab.it/1939'],
            ['https://TurboLab.it/1939'],
            ['HTTPS://WWW.TURBOLAB.IT/1939'],
            ['https://Dev0.TurboLab.it/1939'],
            ['https://next.turbolab.it/1939'],
            ['//www.turbolab.it/1939'],
            ['/1939'],
        ];
    }


    #[DataProvider('internalUrlProvider')]
    public function testOurHostHoweverItIsWritten(string $url) : void
    {
        $this->assertTrue( static::getFactory()->getArticleUrlGenerator()->isInternalUrl($url), "$url is ours" );
    }


    public static function externalUrlProvider() : array
    {
        return [
            ['https://example.com/1939'],
            ['https://www.example.com/1939'],
            ['https://turbolab.it.example.com/1939'],
            ['https://www.turbolab.it.example.com/1939'],
            ['https://wwwturbolab.it/1939'],
            ['https://evilturbolab.it/1939'],
            ['https://turbolab.it@example.com/1939'],
        ];
    }


    #[DataProvider('externalUrlProvider')]
    public function testLookalikeHostsAreNotOurs(string $url) : void
    {
        $this->assertFalse( static::getFactory()->getArticleUrlGenerator()->isInternalUrl($url), "$url is not ours" );
    }


    public function testOurImagesAreKeptHoweverTheHostIsWritten() : void
    {
        $editor = static::getFactory()->createArticleEditor();

        $editor
            ->setTitle('Image host probe ' . bin2hex(random_bytes(4)))
            ->setBody(
                '<p><img src="https://www.turbolab.it/immagini/med/1/spotlight-' . Image::ID_DEFAULT_SPOTLIGHT . '.avif"></p>' .
                '<p><img src="https://TurboLab.it/immagini/reg/27/image-' . Image::ID_404 . '.avif"></p>' .
                '<p><img src="https://www.example.com/immagini/med/1/image-5.avif"></p>'
            );

        $stored = (string)$editor->getEntity()->getBody();

        foreach([Image::ID_DEFAULT_SPOTLIGHT, Image::ID_404] as $imageId) {
            $this->assertStringContainsString('src="==###immagine::id::' . $imageId . '###=="', $stored);
        }

        $this->assertSame( 1, substr_count($stored, '*** IMMAGINE ESTERNA RIMOSSA AUTOMATICAMENTE ***'),
            "The image from another host, and only that one, is removed" );
    }
}
