<?php
namespace App\Tests\Smoke;

use App\Enum\ImageSize;
use App\Service\Cms\Image;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;


class ImageUrlTest extends BaseT
{
    #[TestWith(['gif'])]
    #[TestWith(['bmp'])]
    public function testAFormatNoImageIsBuiltInRedirectsToTheImage(string $extension) : void
    {
        // the right address with an extension no image is built in (an old .gif link, a hand-made .bmp): the image in
        // a format it is built in, as for any other wrong spelling of the address, never a server error
        $image      = static::getFactory()->createImage()->load(Image::ID_DEFAULT_SPOTLIGHT);
        $wrongUrl   = preg_replace('/\.[a-z]+$/', ".$extension", $image->getUrl(ImageSize::REG));

        $this->browse($wrongUrl);
        $response = static::$client->getResponse();

        $this->assertSame(Response::HTTP_MOVED_PERMANENTLY, $response->getStatusCode());
        $this->assertMatchesRegularExpression(
            '/-' . $image->getId() . '\.(avif|webp|png|jpg)$/', (string)$response->headers->get('Location')
        );
    }


    // the controller converts the size of the address once the image is loaded: a missing image gets the 404 image in
    // that size, a size that is none gets it in MED, in each of the three addresses. Never the plain 404 page that a
    // route argument typed as the enum would answer
    #[TestWith(['/immagini/huge/1/spotlight-1.avif', ImageSize::MED])]
    #[TestWith(['/immagini/1/huge', ImageSize::MED])]
    #[TestWith(['/immagini/huge/spotlight-1.avif', ImageSize::MED])]
    #[TestWith(['/immagini/huge/1/nonexistent-99999999.avif', ImageSize::MED])]
    #[TestWith(['/immagini/reg/1/nonexistent-99999999.avif', ImageSize::REG])]
    #[TestWith(['/immagini/99999999', ImageSize::MAX])]
    public function testAMissingImageOrSizeGetsThe404Image(string $path, ImageSize $expectedSize) : void
    {
        $this->browse( $this->generateUrl() . ltrim($path, '/') );
        $response = static::$client->getResponse();

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), $path);
        $this->assertStringStartsWith('image/', (string)$response->headers->get('Content-Type'), $path);
        $this->assertSame(
            static::getFactory()->createImageCollection()->get404()->getContent($expectedSize), $response->getContent(),
            "$path must answer the 404 image in {$expectedSize->value}"
        );
    }


    // the short address without a size: the largest one
    public function testTheShortUrlWithoutSizeIsTheLargest() : void
    {
        $image      = static::getFactory()->createImage()->load(Image::ID_DEFAULT_SPOTLIGHT);
        $shortUrl   = $image->getShortUrl(ImageSize::MAX);
        $this->assertSame($this->generateUrl() . 'immagini/' . $image->getId(), $shortUrl);

        $this->browse($shortUrl);
        $response = static::$client->getResponse();

        $this->assertSame(Response::HTTP_MOVED_PERMANENTLY, $response->getStatusCode());
        $this->assertSame($image->getUrl(ImageSize::MAX), $response->headers->get('Location'));
    }
}
