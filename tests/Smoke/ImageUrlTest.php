<?php
namespace App\Tests\Smoke;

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
        $wrongUrl   = preg_replace('/\.[a-z]+$/', ".$extension", $image->getUrl(Image::SIZE_REG));

        $this->browse($wrongUrl);
        $response = static::$client->getResponse();

        $this->assertSame(Response::HTTP_MOVED_PERMANENTLY, $response->getStatusCode());
        $this->assertMatchesRegularExpression(
            '/-' . $image->getId() . '\.(avif|webp|png|jpg)$/', (string)$response->headers->get('Location')
        );
    }
}
