<?php
namespace App\Tests\Editor;

use App\Enum\ImageBuildFormat;
use App\Enum\ImageSize;
use App\Enum\WatermarkPosition;
use App\Service\Cms\Image;
use App\Service\Cms\ImageEditor;
use App\Tests\BaseT;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\File\UploadedFile;


/**
 * An image is built on demand in whatever format is requested (AVIF on the web, PNG for og:image and the
 * newsletter, ...), and nginx serves any built file directly. ImageEditor::clearCached() used to delete
 * only the files of the format of the current request (AVIF, for the editor AJAX calls and the CLI), so:
 *
 *  - after a watermark change, the other formats kept the old watermark until the next deploy;
 *  - a deleted image stayed reachable in the other formats until the next deploy.
 *
 * @see \App\Service\Cms\ImageEditor::clearCached()
 */
class ImageClearCachedTest extends BaseT
{
    private array $tmpFiles = [];
    private ?ImageBuildFormat $previousBuildFormat = null;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();
        // the build format is static: restore it, for the tests that run next in this process
        $this->previousBuildFormat = new ReflectionProperty(Image::class, 'buildFileExtension')->getValue();
    }


    #[\Override]
    protected function tearDown() : void
    {
        new ReflectionProperty(Image::class, 'buildFileExtension')->setValue(null, $this->previousBuildFormat);

        foreach($this->tmpFiles as $file) {
            @unlink($file);
        }
        $this->tmpFiles = [];
        parent::tearDown();
    }


    public function testWatermarkChangeClearsEveryFormat() : void
    {
        $image = $this->uploadAndBuildEveryFormat();

        try {
            // the editor AJAX request runs in its own format
            Image::setBuildFormat(ImageBuildFormat::AVIF);
            $image->setWatermarkPosition(WatermarkPosition::TOP_LEFT);

            foreach(ImageBuildFormat::cases() as $format) {

                Image::setBuildFormat($format);
                foreach(ImageSize::cases() as $size) {
                    $this->assertFalse($image->tryPreBuilt($size), "The {$size->value} {$format->value} build survived the watermark change");
                }
            }

        } finally {
            $image->delete();
        }
    }


    public function testDeleteLeavesNoBuildBehind() : void
    {
        $image = $this->uploadAndBuildEveryFormat();

        $getBuiltFilePath = new ReflectionMethod(Image::class, 'getBuiltFilePath');
        $arrBuiltFiles = [];
        foreach(ImageBuildFormat::cases() as $format) {
            foreach([ImageSize::MED, ImageSize::MAX] as $size) {

                $filePath = $getBuiltFilePath->invoke($image, $size, false, $format);
                $this->assertFileExists($filePath);
                $arrBuiltFiles[] = $filePath;
            }
        }

        $originalFilePath = $image->getOriginalFilePath();

        // the delete request (editor AJAX or ImagesDelete cron) runs in its own format
        Image::setBuildFormat(ImageBuildFormat::AVIF);
        $image->delete();

        $this->assertFileDoesNotExist($originalFilePath);
        foreach($arrBuiltFiles as $filePath) {
            $this->assertFileDoesNotExist($filePath, "A build of the deleted image survived, and nginx would keep serving it");
        }
    }


    private function uploadAndBuildEveryFormat() : ImageEditor
    {
        // tempnam() creates the file it names, and the fixture goes to that name + extension: tearDown() removes both
        $tmpName = tempnam(sys_get_temp_dir(), 'tli_imgcache_');
        $path    = "$tmpName.png";
        $this->tmpFiles[] = $tmpName;
        $this->tmpFiles[] = $path;
        imagepng(imagecreatetruecolor(400, 400), $path);

        $file   = new UploadedFile($path, 'cache-test.png', 'image/png', null, true /* test mode */);
        $image  = static::getFactory()->createImageEditor()->createFromUploadedFile($file);

        foreach(ImageBuildFormat::cases() as $format) {

            Image::setBuildFormat($format);
            foreach([ImageSize::MED, ImageSize::MAX] as $size) {
                $image->build($size);
                $this->assertTrue($image->tryPreBuilt($size), "The {$size->value} {$format->value} build is missing");
            }
        }

        return $image;
    }
}
