<?php
namespace App\Tests\Editor;

use App\Enum\ImageBuildFormat;
use App\Enum\ImageFormat;
use App\Enum\ImageSize;
use App\Enum\WatermarkPosition;
use App\Service\Cms\Image;
use App\Service\Cms\ImageEditor;
use App\Tests\BaseT;
use App\Tests\ImageFixtures;
use Imagick;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;


/**
 * An image much thinner than the box of a size (1x4000, or a 4000x1 line) is built with its short side at 1 px, never
 * 0: fitted into the 178x100 box of min, a 1x4000 image is 0.025 px wide, and that rounded to 0. Imagine's Box refuses
 * a side of 0, so every still of such an image failed to build and its address answered 500, in every size and format
 * (2026-11-29). The animated WebP got built only because Imagick reads a 0 as "keep the proportions". Nothing refuses
 * such an image at the upload: the per-side cap accepts 12000x1 and 1x12000 (ImageUploadPixelCapTest).
 *
 * As a visitor would ask for it, through the controller, each address once, so each variant gets built. The watermark
 * is on: none of these gets it, since it needs 300x300 (a 1 px side can't take it), and min never does.
 *
 * @see \App\Service\Cms\Image::getBuildSize()
 */
class ImageExtremeAspectRatioBuildTest extends BaseT
{
    private ?ImageBuildFormat $previousBuildFormat = null;
    private ?int $imageId = null;
    private ?string $tmpFile = null;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();
        // the build format is static, and the controller sets it: restore it, for the tests that run next in this process
        $this->previousBuildFormat = new ReflectionProperty(Image::class, 'buildFileExtension')->getValue();
    }


    #[\Override]
    protected function tearDown() : void
    {
        new ReflectionProperty(Image::class, 'buildFileExtension')->setValue(null, $this->previousBuildFormat);

        // loaded again: every request rebooted the kernel, and its entity manager with it. delete() clears the cache too
        if( $this->imageId !== null ) {
            static::getFactory()->createImageEditor()->load($this->imageId)->delete();
        }

        if( $this->tmpFile !== null && file_exists($this->tmpFile) ) {
            unlink($this->tmpFile);
        }

        $this->imageId = $this->tmpFile = null;
        parent::tearDown();
    }


    #[TestWith([1, 4000, false])]
    #[TestWith([4000, 1, false])]
    #[TestWith([1, 4000, true])]
    #[TestWith([4000, 1, true])]
    public function testEverySizeInEveryFormatHasNoSideBelowOnePixel(int $width, int $height, bool $animated) : void
    {
        $image = $this->upload($width, $height, $animated);

        $this->assertSame($animated, $image->canBeBuiltAnimated());
        $this->assertNotSame(WatermarkPosition::DISABLED, $image->getWatermarkPosition(),
            "Fixture: the watermark must be on, so that the sizes taking one go through it");

        foreach(ImageBuildFormat::cases() as $format) {
            foreach(ImageSize::cases() as $size) {

                // the long side fills the box, the short one is 1 px
                $expected   = $width > $height ? [$size->getWidth(), 1] : [1, $size->getHeight()];
                $label      = "{$width}x{$height}" . ($animated ? ' animated' : '') . ", {$size->value} {$format->value}";

                $url = static::getFactory()->getImageUrlGenerator()->generateUrl($image, $size, format: $format);
                $this->browse($url);
                $response = static::$client->getResponse();
                $content  = (string)$response->getContent();

                preg_match('/<title>(.*?)<\/title>/s', $content, $arrError);
                $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), "$label: " . ($arrError[1] ?? ''));

                $mimeType = 'image/' . ($format === ImageBuildFormat::JPG ? 'jpeg' : $format->value);
                $this->assertSame($mimeType, $response->headers->get('Content-Type'), $label);

                $this->assertSame($expected, array_slice(getimagesizefromstring($content), 0, 2), $label);

                if( $animated && $format === Image::ANIMATED_BUILD_FORMAT ) {
                    $this->assertAnimation($content, $expected, $label);
                }
            }
        }
    }


    // every frame of the animated WebP is there, at the size of the still
    private function assertAnimation(string $content, array $expected, string $label) : void
    {
        $frames = new Imagick();
        $frames->readImageBlob($content);
        $frames = $frames->coalesceImages();

        $this->assertSame(2, $frames->getNumberImages(), "$label: both frames");
        foreach($frames as $index => $frame) {
            $this->assertSame($expected, [$frame->getImageWidth(), $frame->getImageHeight()], "$label, frame $index");
        }
    }


    // a file of its own at every run: image.hash is unique
    private function upload(int $width, int $height, bool $animated) : ImageEditor
    {
        if($animated) {

            $gif = ImageFixtures::decodableGif($width, $height, [
                [$width, $height, 0, 0, ImageFixtures::RED], [$width, $height, 0, 0, ImageFixtures::BLUE]
            ]);

            // a comment block (16 random characters) before the trailer
            $bytes = substr($gif, 0, -1) . "\x21\xFE\x10" . bin2hex( random_bytes(8) ) . "\x00\x3B";

        } else {

            $gd = imagecreatetruecolor($width, $height);
            for($x = 0; $x < $width; $x++) {
                for($y = 0; $y < $height; $y++) {
                    imagesetpixel($gd, $x, $y, random_int(0, 0xFFFFFF));
                }
            }

            ob_start();
            imagepng($gd);
            $bytes = ob_get_clean();
        }

        $this->tmpFile = tempnam(sys_get_temp_dir(), 'tli_extreme_ratio_');
        file_put_contents($this->tmpFile, $bytes);

        $extension  = ($animated ? ImageFormat::GIF : ImageFormat::PNG)->value;
        $image      =
            static::getFactory()->createImageEditor()
                ->createFromUploadedFile(
                    new UploadedFile($this->tmpFile, "linea-sottile-{$width}x{$height}.$extension", null, null, true /* test mode */)
                );

        $this->imageId = $image->getId();
        return $image;
    }
}
