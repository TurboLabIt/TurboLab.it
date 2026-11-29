<?php
namespace App\Tests\Editor;

use App\Enum\ImageBuildFormat;
use App\Enum\ImageFormat;
use App\Enum\ImageSize;
use App\Service\Cms\Image;
use App\Service\Cms\ImageEditor;
use App\Service\Cms\ImageFrames;
use App\Tests\BaseT;
use App\Tests\ImageFixtures;
use Imagick;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;


/**
 * An animated GIF/WebP requested as WebP is built as an animated WebP, in every size, watermarked frame by frame.
 * In any other format, and for any other image (APNG and AVIF sequences included: Imagick can't read their
 * frames here), the build is a still. A single-frame "animated" WebP is a still (animated = 0), even though
 * GD can't open it.
 *
 * getUrl() points to the animated WebP of an animated GIF/WebP.
 *
 * Only one animated build runs at a time: a request that can't get its turn in time throws.
 *
 * @see \App\Service\Cms\Image::build()
 */
class ImageAnimatedBuildTest extends BaseT
{
    // a 600x400 canvas: [size, width, height, watermarked]
    const array EXPECTED_SIZES = [
        [ImageSize::MIN, 150, 100, false],
        [ImageSize::MED, 375, 250, false],   // the watermark needs 300x300
        [ImageSize::REG, 600, 400, true],
        [ImageSize::MAX, 600, 400, true],
    ];

    const array RGB = [[255, 0, 0], [0, 0, 255], [0, 255, 0]];

    private array $tmpFiles = [];
    private ?ImageBuildFormat $previousBuildFormat = null;
    private int $previousWaitSeconds = 0;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();
        // the build format is static: restore it, for the tests that run next in this process
        $this->previousBuildFormat = new ReflectionProperty(Image::class, 'buildFileExtension')->getValue();
        $this->previousWaitSeconds = new ReflectionProperty(Image::class, 'animatedBuildWaitSeconds')->getValue();
    }


    #[\Override]
    protected function tearDown() : void
    {
        new ReflectionProperty(Image::class, 'buildFileExtension')->setValue(null, $this->previousBuildFormat);
        new ReflectionProperty(Image::class, 'animatedBuildWaitSeconds')->setValue(null, $this->previousWaitSeconds);

        foreach($this->tmpFiles as $file) {
            @unlink($file);
        }
        $this->tmpFiles = [];
        parent::tearDown();
    }


    public function testAnimatedGif() : void
    {
        $gif = ImageFixtures::decodableGif(600, 400, [
            [600, 400, 0, 0, ImageFixtures::RED], [600, 400, 0, 0, ImageFixtures::BLUE], [600, 400, 0, 0, ImageFixtures::GREEN]
        ]);

        $this->checkAnimatedBuilds( $this->upload($gif, 'animazione.gif') );
    }


    public function testAnimatedWebp() : void
    {
        $webp = ImageFixtures::animatedWebpFromGd($this->gdFill(0xFF0000), $this->gdFill(0x0000FF), $this->gdFill(0x00FF00));
        $this->checkAnimatedBuilds( $this->upload($webp, 'animazione.webp') );
    }


    public function testSingleFrameAnimatedWebpIsAStill() : void
    {
        $webp = ImageFixtures::animatedWebpFromGd($this->gdFill(0xFF0000));
        $image = $this->upload($webp, 'animazione-singola.webp');

        try {
            $this->assertFalse($image->isAnimated());
            $this->assertFalse(@imagecreatefromwebp($image->getOriginalFilePath()), 'GD reads this file now: the Imagick detour may be useless');
            $this->checkStillBuilds($image, [ImageBuildFormat::WEBP, ImageBuildFormat::AVIF]);

        } finally {
            $image->delete();
        }
    }


    public function testApngIsFlaggedButBuiltAsAStill() : void
    {
        $image = $this->upload(ImageFixtures::apngFromGd($this->gdFill(0xFF0000), $this->gdFill(0x0000FF)), 'animazione.png');

        try {
            $this->assertTrue($image->isAnimated());
            $this->assertFalse($image->canBeBuiltAnimated());
            $this->assertStringEndsWith(
                '.' . Image::getClientSupportedBestFormat()->value, parse_url($image->getUrl(ImageSize::REG), PHP_URL_PATH)
            );
            $this->checkStillBuilds($image, [ImageBuildFormat::WEBP, ImageBuildFormat::AVIF]);

        } finally {
            $image->delete();
        }
    }


    public function testBusyAnimatedBuildGivesUp() : void
    {
        $gif = ImageFixtures::decodableGif(600, 400, [[600, 400, 0, 0, ImageFixtures::RED], [600, 400, 0, 0, ImageFixtures::BLUE]]);
        $image = $this->upload($gif, 'animazione.gif');

        // another animated build is running
        $globalLock = static::getFactory()->getLockFactory()->createLock(Image::LOCK_ANIMATED_BUILD);
        $this->assertTrue( $globalLock->acquire() );
        new ReflectionProperty(Image::class, 'animatedBuildWaitSeconds')->setValue(null, 1);

        try {
            Image::setBuildFormat(ImageBuildFormat::WEBP);

            // fail() can't go inside the try: PHPUnit's AssertionFailedError is a RuntimeException too
            $exGaveUp = null;
            try {
                $image->build(ImageSize::REG);

            } catch(RuntimeException $ex) {
                $exGaveUp = $ex;
            }

            $this->assertInstanceOf(RuntimeException::class, $exGaveUp, 'The animated build should give up while another one is running');
            $this->assertStringContainsString('Another animated image is being built', $exGaveUp->getMessage());
            $this->assertFalse($image->tryPreBuilt(ImageSize::REG), 'Nothing must be cached by a build that gave up');

            // the animation is built once the other build is done
            $globalLock->release();
            static::$client->request('GET', $image->getUrl(ImageSize::REG));
            $this->assertResponseStatusCodeSame(200);
            $this->assertResponseHeaderSame('Content-Type', 'image/webp');

        } finally {
            $globalLock->release();
            $image->delete();
        }
    }


    private function checkAnimatedBuilds(ImageEditor $image) : void
    {
        try {
            $this->assertTrue($image->isAnimated());
            $this->assertTrue($image->canBeBuiltAnimated());
            foreach(ImageSize::cases() as $size) {
                $this->assertStringEndsWith('.webp', parse_url($image->getUrl($size), PHP_URL_PATH), "{$size->value} URL");
            }

            Image::setBuildFormat(ImageBuildFormat::WEBP);
            foreach(static::EXPECTED_SIZES as [$size, $width, $height, $watermarked]) {

                $image->build($size);
                $this->assertSame('image/webp', $image->getBuiltImageMimeType());

                $built = $this->builtFilePath($image, $size);
                $this->assertSame(3, ImageFrames::read($built, ImageFormat::WEBP)->frames, "{$size->value}: every frame must be there");

                $frames = new Imagick('webp:' . $built)->coalesceImages();
                foreach($frames as $index => $frame) {

                    $this->assertSame([$width, $height], [$frame->getImageWidth(), $frame->getImageHeight()], "{$size->value}, frame $index");
                    $this->assertColor(static::RGB[$index], $frame, intdiv($width, 2), intdiv($height, 2), "{$size->value}, frame $index");
                    $this->assertSame(
                        $watermarked, $this->hasWatermark($frame, static::RGB[$index]),
                        "{$size->value}, frame $index: watermark " . ($watermarked ? 'missing' : 'unexpected')
                    );
                }
            }

            // any other format is the still: the first frame
            $this->checkStillBuilds($image, [ImageBuildFormat::AVIF, ImageBuildFormat::PNG]);

        } finally {
            $image->delete();
        }
    }


    private function checkStillBuilds(ImageEditor $image, array $formats) : void
    {
        foreach($formats as $format) {

            Image::setBuildFormat($format);
            foreach(static::EXPECTED_SIZES as [$size, $width, $height]) {

                $image->build($size);
                $built = $this->builtFilePath($image, $size);

                // a built file read as the file it is: the format of its extension
                $this->assertLessThanOrEqual(1, ImageFrames::read($built, ImageFormat::from($format->value))->frames, "{$size->value} {$format->value} must be a still");
                $this->assertSame([$width, $height], array_slice(getimagesize($built), 0, 2), "{$size->value} {$format->value}");
            }
        }
    }


    private function hasWatermark(Imagick $frame, array $fillRgb) : bool
    {
        // the watermark goes bottom-left: look for pixels far from the fill color there
        $height = $frame->getImageHeight();
        for($x = 5; $x < 170; $x += 3) {
            for($y = $height - 30; $y < $height - 2; $y += 3) {

                $pixel = $frame->getImagePixelColor($x, $y)->getColor();
                if( abs($pixel['r'] - $fillRgb[0]) + abs($pixel['g'] - $fillRgb[1]) + abs($pixel['b'] - $fillRgb[2]) > 60 ) {
                    return true;
                }
            }
        }

        return false;
    }


    private function assertColor(array $expectedRgb, Imagick $frame, int $x, int $y, string $message) : void
    {
        // lossy WebP may shift a flat color a little
        $pixel = $frame->getImagePixelColor($x, $y)->getColor();
        foreach(['r', 'g', 'b'] as $index => $channel) {
            $this->assertEqualsWithDelta($expectedRgb[$index], $pixel[$channel], 12, $message);
        }
    }


    private function upload(string $bytes, string $fileName) : ImageEditor
    {
        $path = tempnam(sys_get_temp_dir(), 'tli_animbuild_');
        $this->tmpFiles[] = $path;
        file_put_contents($path, $bytes);

        return
            static::getFactory()->createImageEditor()
                ->createFromUploadedFile( new UploadedFile($path, $fileName, null, null, true /* test mode */) );
    }


    private function gdFill(int $rgb) : \GdImage
    {
        $gd = imagecreatetruecolor(600, 400);
        imagefill($gd, 0, 0, $rgb);
        return $gd;
    }


    private function builtFilePath(Image $image, ImageSize $size) : string
    {
        return new ReflectionMethod(Image::class, 'getBuiltFilePath')->invoke($image, $size, false);
    }
}
