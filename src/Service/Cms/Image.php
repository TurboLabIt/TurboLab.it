<?php
namespace App\Service\Cms;

use App\Entity\Cms\Image as ImageEntity;
use App\Enum\ImageBuildFormat;
use App\Enum\ImageFormat;
use App\Enum\ImageSize;
use App\Enum\WatermarkPosition;
use App\Exception\ImageLogicException;
use App\Exception\ImageNotFoundException;
use App\Repository\Cms\ImageRepository;
use App\Service\Factory;
use App\Trait\AuthorableTrait;
use DateTimeImmutable;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TurboLabIt\BaseCommand\Service\ProjectDir;
use Imagine\Gd\Imagine;
use Imagine\Image\Box;
use Imagine\Image\ImageInterface;
use Imagine\Image\Point;
use Imagick;
use ImagickPixel;
use RuntimeException;

use function Symfony\Component\Clock\now;


/**
 * @link https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md
 */
class Image extends BaseCmsService
{
    const string ENTITY_CLASS           = ImageEntity::class;
    const string NOT_FOUND_EXCEPTION    = ImageNotFoundException::class;

    const int ID_404                    = 26661;    // 👀 https://turbolab.it/immagini/26661/reg
    const int ID_DEFAULT_SPOTLIGHT      = 1;        // 👀 https://turbolab.it/immagini/1/reg
    const array IDS_NEWSLETTER_SPOTLIGHT = [
        25141,  // 👀 https://turbolab.it/immagini/25141/reg
        25142,  // 👀 https://turbolab.it/immagini/25142/reg
        25143,  // 👀 https://turbolab.it/immagini/25143/reg
        26853,  // 👀 https://turbolab.it/immagini/26853/reg
        26854,  // 👀 https://turbolab.it/immagini/26854/reg
        26855,  // 👀 https://turbolab.it/immagini/26855/reg
    ];

    const int ID_CHRISTMAS_SPOTLIGHT    = 25523; // 👀 https://turbolab.it/immagini/25523/reg

    const bool BUILD_CACHE_ENABLED                  = true;
    const ?ImageBuildFormat BUILD_FORMAT_FORCED     = null;

    const string WIDTH  = 'width';
    const string HEIGHT = 'height';

    // reject originals whose width OR height exceeds this many pixels
    const int RESOLUTION_MAX = 12000;

    // animated images (all frames are decoded and processed at once): max width OR height, max number of frames,
    // and max total pixels (canvas width x height x frames): ~5.2 GB of RAM when building them (measured: ~13 MB/MP).
    // It relies on config/custom/imagemagick-policy.xml (8 GiB memory + 8 GiB map + 8 GiB disk): code can't raise
    // ImageMagick's system policy, and with Ubuntu's default one it silently drops frames past ~300 MP instead of failing
    const int RESOLUTION_MAX_ANIMATED   = 4096;
    const int ANIMATED_FRAMES_MAX       = 1860;
    const int ANIMATED_PIXEL_BUDGET     = 400_000_000;

    // animated GIF/WebP are built as animated WebP, in every size, when requested as WebP. Imagick can't read all
    // the frames of an APNG (needs ffmpeg) or of an AVIF sequence (libheif): those are always built as stills
    const array ANIMATED_BUILD_SOURCE_FORMATS       = [ImageFormat::GIF, ImageFormat::WEBP];
    const ImageBuildFormat ANIMATED_BUILD_FORMAT    = ImageBuildFormat::WEBP;
    const int ANIMATED_WEBP_QUALITY                 = 75;
    const string LOCK_ANIMATED_BUILD                = 'image-build-animated';
    const int ANIMATED_BUILD_TIME_LIMIT             = 300;
    // how long a request waits for another animated build to finish, before giving up
    protected static int $animatedBuildWaitSeconds = 60;

    // the titles of uploaded images start as the file name: getTitle() drops the trailing extension(s), eg: "foto.jpg.png"
    const string REGEX_TITLE_FILE_EXTENSION = '/(\.(avif|webp|png|jpe?g|gif|svg))+$/i';

    // the usual logo's own file, not images/logo/turbolab.it.png: that link follows the season (LogoManagerCommand), and
    // the copies keep their watermark until the deploy empties their cache, long after the season
    const string WATERMARK_FILEPATH     = 'images/logo/2013/turbolab.it-2013-finale-tiny.png';
    const int WATERMARK_WIDTH_PERCENT   = 25;
    const int WATERMARK_OPACITY         = 100;
    const int WATERMARK_MIN_SIZE        = 175;
    const array MIN_WATERMARKABLE_SIZES = [
        self::WIDTH     => 300,
        self::HEIGHT    => 300,
    ];

    const int HOW_MANY_FILES_PER_FOLDER = 5000;

    const string UPLOADED_IMAGES_FOLDER_NAME = parent::UPLOADED_ASSET_FOLDER_NAME . "/images";

    protected ProjectDir $projectDir;
    #[\Override]
    protected ImageEntity $entity;
    protected static ?ImageBuildFormat $buildFileExtension  = null;
    protected ?string $lastBuiltImageMimeType               = null;
    protected int $tempOrder                                = 1;

    use AuthorableTrait;


    public function __construct(protected Factory $factory)
    {
        $this->clear();
        $this->projectDir = $factory->getProjectDir();
        if( empty(static::$buildFileExtension) ) {
            static::$buildFileExtension = static::getClientSupportedBestFormat();
        }
    }

    //<editor-fold defaultstate="collapsed" desc="*** 🗄️ Database ORM entity ***">
    #[\Override]
    public function getRepository() : ImageRepository
    {
        return $this->factory->getEntityManager()->getRepository(ImageEntity::class);
    }

    public function setEntity(?ImageEntity $entity = null) : static
    {
        $this->entity = $entity ?? new (static::ENTITY_CLASS)();
        return $this;
    }

    public function getEntity() : ?ImageEntity { return $this->entity ?? null; }
    //</editor-fold>


    public function loadSpotlightForNewsletter() : static
    {
        $spotlightId = array_rand(array_flip(static::IDS_NEWSLETTER_SPOTLIGHT));
        return $this->load($spotlightId);
    }


    public function getOriginalFileName() : string
    {
        $imageId = $this->entity->getId();
        if( empty($imageId) ) {
            throw new ImageLogicException("Cannot get the name of an Image without ID");
        }

        $format = $this->entity->getFormat();
        if( empty($format) ) {
            throw new ImageLogicException("Cannot get the name of an Image without format");
        }

        return implode('.', [$imageId, $format->value]);
    }


    public function getOriginalFilePath() : string
    {
        $imageFolderMod = $this->getFolderMod();
        $fileName       = $this->getOriginalFileName();

        return
            $this->projectDir->createVarDirFromFilePath(
                static::UPLOADED_IMAGES_FOLDER_NAME . "/originals/$imageFolderMod/$fileName"
            );
    }


    public function getFolderMod() : int
    {
        $imageId = $this->entity->getId();
        if( empty($imageId) ) {
            throw new ImageLogicException("Cannot get the FolderMod of an Image without ID");
        }

        return (int)ceil($imageId / static::HOW_MANY_FILES_PER_FOLDER);
    }


    // the format of a request (an image URL's extension) goes through ImageBuildFormat::fromInput() first
    public static function setBuildFormat(ImageBuildFormat $format) : void
    {
        static::$buildFileExtension = $format;
    }


    public function getBuiltFileName(?ImageBuildFormat $format = null) : string
    {
        $fileName = $this->getOriginalFileName();
        return pathinfo($fileName, PATHINFO_FILENAME) . "." . ($format ?? static::$buildFileExtension)->value;
    }


    protected function getBuiltFilePath(ImageSize $size, bool $createBuildFolder, ?ImageBuildFormat $format = null) : string
    {
        $imageFolderMod     = $this->getFolderMod();
        $fileName           = $this->getBuiltFileName($format);
        $relativeFilePath   = static::UPLOADED_IMAGES_FOLDER_NAME . "/cache/{$size->value}/$imageFolderMod/$fileName";
        return
            $createBuildFolder
                ? $this->projectDir->createVarDirFromFilePath($relativeFilePath)
                : $this->projectDir->getVarDirFromFilePath($relativeFilePath);
    }


    public function tryPreBuilt(ImageSize $size) : bool
    {
        $builtFilePath = $this->getBuiltFilePath($size, false);
        $exists = file_exists($builtFilePath) && static::BUILD_CACHE_ENABLED;
        $this->lastBuiltImageMimeType = $exists ? mime_content_type($builtFilePath) : null;
        return $exists;
    }


    public function build(ImageSize $size) : static
    {
        $originalFilePath = $this->getOriginalFilePath();

        if( !file_exists($originalFilePath) ) {
            throw new ImageNotFoundException("Original image file not found! The expected path was ##$originalFilePath##");
        }

        if( $this->isBuiltAnimated() ) {
            return $this->buildAnimated($size, $originalFilePath);
        }

        $phpImagine = $this->openStill($originalFilePath);

        // the size of the decoded image, not getimagesize(): on a GIF the latter is the logical screen, while
        // GD decodes only the first frame, which can be smaller
        $iwidth     = $phpImagine->getSize()->getWidth();
        $iheight    = $phpImagine->getSize()->getHeight();

        [$width, $height, $downscale] = $this->getBuildSize($iwidth, $iheight, $size);

        if($downscale) {

            $phpImagine->resize(new Box($width, $height), ImageInterface::FILTER_MITCHELL);

        } else {

            // "resizing" the image to... the same size prevents the watermark to become "very black"
            $phpImagine->resize(new Box($iwidth, $iheight));
        }

        //
        $outputFilePath =
            $this
                ->applyWatermark($phpImagine, $size)
                ->getBuiltFilePath($size, true);

        // written aside, then renamed, as the animated build is: GD creates the file before encoding into it, and a
        // concurrent request for the same image (tryPreBuilt() only checks that it exists) would get it empty. No lock
        // here, so each build writes its own temporary file: the last rename wins, and every one is complete
        $tempFilePath = $outputFilePath . '.' . bin2hex( random_bytes(4) ) . '.part';

        try {
            $phpImagine->save($tempFilePath, [
                // Imagine reads the format from the extension, which the temporary file doesn't have
                'format'                => pathinfo($outputFilePath, PATHINFO_EXTENSION),
                'flatten'               => true,
                'jpeg_quality'          => '80',
                'png_compression_level' => 9,
                'avif_quality'          => 40,
            ]);

            rename($tempFilePath, $outputFilePath);

        } finally {
            // left behind only by a save that failed
            if( file_exists($tempFilePath) ) {
                unlink($tempFilePath);
            }
        }

        $this->lastBuiltImageMimeType = mime_content_type($outputFilePath);

        return $this;
    }


    /**
     * The size to build: the image fitted into the box of $size if it's bigger, else its own size (never upscaled)
     *
     * @return array{0: int, 1: int, 2: bool} width, height, whether it's a downscale
     */
    protected function getBuildSize(int $iwidth, int $iheight, ImageSize $size) : array
    {
        $ratio  = $iwidth / $iheight;
        $width  = $size->getWidth();
        $height = $size->getHeight();

        if ($width / $height > $ratio) {
            $width = $height * $ratio;
        } else {
            $height = $width / $ratio;
        }

        // never below 1 px: an image much thinner than the box (1x4000 is 0.025 px wide in min) rounded to 0, which
        // Imagine's Box refuses, so its address answered 500 (Imagick reads a 0 as "keep the proportions")
        $width  = max(1, (int)round($width));
        $height = max(1, (int)round($height));

        $downscale = $iwidth > $width || $iheight > $height;
        return $downscale ? [$width, $height, true] : [$iwidth, $iheight, false];
    }


    /**
     * The width and height of the build of $size, read from the original without building it: for an <img>, so that
     * the page keeps the image's space while it arrives. Null when the original can't be read
     *
     * @return array{0: int, 1: int}|null
     */
    public function getBuildDimensions(ImageSize $size) : ?array
    {
        $originalFilePath   = $this->getOriginalFilePath();
        $arrImageSize       = is_file($originalFilePath) ? getimagesize($originalFilePath) : false;

        if( $arrImageSize === false || empty($arrImageSize[0]) || empty($arrImageSize[1]) ) {
            return null;
        }

        [$width, $height] = $this->getBuildSize($arrImageSize[0], $arrImageSize[1], $size);
        return [$width, $height];
    }


    /**
     * 📚 https://symfony.com/doc/current/the-fast-track/en/23-imagine.html#optimizing-images-with-imagine
     * 📚 https://github.com/php-imagine/Imagine
     */
    protected function openStill(string $originalFilePath) : ImageInterface
    {
        // GD reads only the first frame of a GIF, which can be smaller than the canvas, and can't read an animated
        // WebP at all, not even a single-frame one. Imagick reads just that first frame and merges it onto the canvas
        if( $this->needsImagickForStill($originalFilePath) ) {

            $firstFrame = $this->readFramesWithImagick($originalFilePath, '[0]');
            $firstFrame->setImageFormat(ImageFormat::PNG->value);
            return new Imagine()->load( $firstFrame->getImageBlob() );
        }

        return new Imagine()->open($originalFilePath);
    }


    protected function needsImagickForStill(string $originalFilePath) : bool
    {
        return match( $this->getFormat() ) {
            ImageFormat::GIF    => $this->isAnimated(),
            ImageFormat::WEBP   => ImageFrames::read($originalFilePath, ImageFormat::WEBP, 1)->animationContainer,
            default             => false
        };
    }


    /**
     * The frames of the original (all of them, or those of $frameSelector, eg: "[0]"), each one merged onto the
     * whole canvas, the way browsers show them
     */
    protected function readFramesWithImagick(string $originalFilePath, string $frameSelector = '') : Imagick
    {
        // explicit coder: ImageMagick never sniffs the format of an uploaded file
        $source = new Imagick($this->getFormat()->value . ':' . $originalFilePath . $frameSelector);

        // the canvas not covered by a frame is transparent, as in browsers: ImageMagick would paint it with the
        // "background color" declared by the file
        foreach($source as $frame) {
            $frame->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
            $frame->setImageBackgroundColor(new ImagickPixel('transparent'));
        }

        $frames = $source->coalesceImages();
        $source->clear();

        return $frames;
    }


    protected function buildAnimated(ImageSize $size, string $originalFilePath) : static
    {
        $outputFilePath = $this->getBuiltFilePath($size, true);

        // concurrent first requests for the same variant: one builds it, the others wait and find it built
        $variantLock =
            $this->factory->getLockFactory()
                ->createLock('image-build-' . $this->getId() . "-{$size->value}-" . static::ANIMATED_BUILD_FORMAT->value);

        $variantLock->acquire(true);

        try {
            if( !file_exists($outputFilePath) ) {
                $this->buildAnimatedOneAtATime($size, $originalFilePath, $outputFilePath);
            }

        } finally {
            $variantLock->release();
        }

        $this->lastBuiltImageMimeType = mime_content_type($outputFilePath);

        return $this;
    }


    protected function buildAnimatedOneAtATime(ImageSize $size, string $originalFilePath, string $outputFilePath) : void
    {
        // one animated build at a time, server-wide: each one can take a few GB of RAM (see ANIMATED_PIXEL_BUDGET)
        $globalLock = $this->factory->getLockFactory()->createLock(static::LOCK_ANIMATED_BUILD);
        $deadline   = microtime(true) + static::$animatedBuildWaitSeconds;

        while( !$globalLock->acquire(false) ) {

            if( microtime(true) >= $deadline ) {
                throw new RuntimeException("Another animated image is being built, try again later");
            }

            usleep(250_000);
        }

        try {
            // raise a lower limit only: 0 (CLI) means none, and set_time_limit() would impose one on the whole process
            $timeLimit = (int)ini_get('max_execution_time');
            if( $timeLimit > 0 && $timeLimit < static::ANIMATED_BUILD_TIME_LIMIT ) {
                set_time_limit(static::ANIMATED_BUILD_TIME_LIMIT);
            }

            $this->encodeAnimated($size, $originalFilePath, $outputFilePath);

        } finally {
            $globalLock->release();
        }
    }


    protected function encodeAnimated(ImageSize $size, string $originalFilePath, string $outputFilePath) : void
    {
        $frames = $this->readFramesWithImagick($originalFilePath);

        [$width, $height, $downscale] = $this->getBuildSize($frames->getImageWidth(), $frames->getImageHeight(), $size);

        $watermark = null;
        $watermarkPlacement = $this->getWatermarkPlacement($width, $height, $size);
        if( $watermarkPlacement !== null ) {

            [$watermarkW, $watermarkH, $watermarkPoint] = $watermarkPlacement;
            $watermark = new Imagick(ImageFormat::PNG->value . ':' . $this->getWatermarkFilePath());
            $watermark->resizeImage($watermarkW, $watermarkH, Imagick::FILTER_MITCHELL, 1);
        }

        foreach($frames as $frame) {

            if($downscale) {
                $frame->resizeImage($width, $height, Imagick::FILTER_MITCHELL, 1);
            }

            $frame->setImagePage($width, $height, 0, 0);

            if( $watermark !== null ) {
                $frame->compositeImage($watermark, Imagick::COMPOSITE_OVER, $watermarkPoint->getX(), $watermarkPoint->getY());
            }

            $frame->stripImage();
            $frame->setImageFormat(static::ANIMATED_BUILD_FORMAT->value);
            $frame->setImageCompressionQuality(static::ANIMATED_WEBP_QUALITY);
        }

        // lossless wins on screen recordings, lossy on video-like content: encode both, keep the smaller
        $animatedWebp = null;
        foreach(['true', 'false'] as $lossless) {

            $frames->setOption('webp:lossless', $lossless);
            $frames->setOption('webp:method', '4');
            $blob = $frames->getImagesBlob();

            if( $animatedWebp === null || strlen($blob) < strlen($animatedWebp) ) {
                $animatedWebp = $blob;
            }
        }

        $frames->clear();

        // written aside, then renamed: nginx serves any file it finds, it must never find a partial one. dumpFile()
        // writes a temporary file of its own in the same folder, and renames it only if the whole write succeeded
        new Filesystem()->dumpFile($outputFilePath, $animatedWebp);
    }


    public function getWatermarkFilePath() : string
    {
        return $this->projectDir->getPublicDirFromFilePath(static::WATERMARK_FILEPATH);
    }


    /**
     * Where and how big the watermark is, on an image of the given size; null when it gets no watermark
     *
     * @return ?array{0: int, 1: int, 2: Point} watermark width, height, position
     */
    protected function getWatermarkPlacement(int $imageW, int $imageH, ImageSize $size) : ?array
    {
        $watermarkPosition = $this->entity->getWatermarkPosition();

        if(
            !$size->isWatermarkable() ||
            $watermarkPosition === WatermarkPosition::DISABLED ||
            $imageW < static::MIN_WATERMARKABLE_SIZES[static::WIDTH] ||
            $imageH < static::MIN_WATERMARKABLE_SIZES[static::HEIGHT]
        ) {
            return null;
        }

        [$watermW, $watermH] = getimagesize( $this->getWatermarkFilePath() );

        $newWatermW = floor( $imageW / 100 * static::WATERMARK_WIDTH_PERCENT );
        $newWatermW = (int)round($newWatermW);

        if( $newWatermW < static::WATERMARK_MIN_SIZE ) {
            $newWatermW = static::WATERMARK_MIN_SIZE;
        }

        $newWatermH = floor( $watermH *  $newWatermW / $watermW );
        $newWatermH = (int)round($newWatermH);

        return [
            $newWatermW, $newWatermH,
            $this->getWatermarkPointPosition($watermarkPosition, $imageW, $imageH, $newWatermW, $newWatermH)
        ];
    }


    public function applyWatermark(ImageInterface $phpImagine, ImageSize $size) : static
    {
        $placement = $this->getWatermarkPlacement($phpImagine->getSize()->getWidth(), $phpImagine->getSize()->getHeight(), $size);
        if( $placement === null ) {
            return $this;
        }

        [$watermarkW, $watermarkH, $watermarkPoint] = $placement;

        /**
         * Mitchell is often the most accurate.
         * @link https://help.autodesk.com/view/ACD/2015/ENU/?guid=GUID-B3BF7F3A-CD5B-46D6-AC89-0BF9AEF27C47
         */
        $watermark = new Imagine()->open( $this->getWatermarkFilePath() );
        $watermark->resize(new Box($watermarkW, $watermarkH), ImageInterface::FILTER_MITCHELL);

        $phpImagine->paste($watermark, $watermarkPoint, static::WATERMARK_OPACITY);
        return $this;
    }


    public function getWatermarkPointPosition(WatermarkPosition $watermarkPosition, int $imageW, int $imageH, int $wmW, int $wmH) : Point
    {
        return
            match($watermarkPosition) {
                WatermarkPosition::TOP_LEFT     => new Point(0, 0),
                WatermarkPosition::TOP_RIGHT    => new Point($imageW - $wmW, 0),
                WatermarkPosition::BOTTOM_RIGHT => new Point($imageW - $wmW, $imageH - $wmH),
                WatermarkPosition::BOTTOM_LEFT  => new Point(0, $imageH - $wmH),
                default                         => throw new ImageLogicException("Unhandled watermark position")
            };
    }


    public function getBuiltImageMimeType() : ?string { return $this->lastBuiltImageMimeType; }


    public function getXSendPath(ImageSize $size) : string
    {
        return
            DIRECTORY_SEPARATOR .
            implode(DIRECTORY_SEPARATOR, [
                static::UPLOADED_ASSET_XSEND_PATH, 'images', 'cache', $size->value, $this->getFolderMod(), $this->getBuiltFileName()
            ]);
    }


    public function getContent(ImageSize $size) : string
    {
        $result = $this->tryPreBuilt($size);

        if( !$result ) {
            $this->build($size);
        }

        $filePath   = $this->getBuiltFilePath($size, false);
        return file_get_contents($filePath);
    }


    public static function getClientSupportedBestFormat() : ImageBuildFormat
    {
        if( !empty(static::BUILD_FORMAT_FORCED) ) {
            return static::BUILD_FORMAT_FORCED;
        }

        $httpAccept = $_SERVER['HTTP_ACCEPT'] ?? '';

        $arrImageFormats = ImageBuildFormat::cases();
        foreach($arrImageFormats as $format) {

            $bestFormatMimeType = 'image/' . $format->value;
            $isSupported = stripos($httpAccept, $bestFormatMimeType) !== false;

            if($isSupported) {
                return $format;
            }
        }

        // the client doesn't support ANY graphic format! Maybe it's running from CLI?
        // let's just return the best format we have
        return array_first($arrImageFormats);
    }


    // an animated GIF/WebP: the animated WebP; any other image: the still, in the best format the client supports
    public function getUrl(ImageSize $size) : string
    {
        $format = $this->canBeBuiltAnimated() ? static::ANIMATED_BUILD_FORMAT : null;
        return $this->factory->getImageUrlGenerator()->generateUrl($this, $size, format: $format);
    }


    public function getMetaUrl(ImageSize $size) : string
    {
        return $this->factory->getImageUrlGenerator()->generateUrl($this, $size, format: ImageBuildFormat::PNG);
    }


    public function getShortUrl(ImageSize $size) : string
    {
        return $this->factory->getImageUrlGenerator()->generateShortUrl($this, $size);
    }


    // $format: the extension of the request as it came, even one that is no format (that one fails afterwards, when
    // the image is built, unless the rest of the address is wrong: then it redirects to the real one)
    public function checkRealUrl(ImageSize $size, ?string $imageFolderMod, string $slugDashId, ?string $format) : ?string
    {
        $candidateUrl   = "/immagini/{$size->value}/$imageFolderMod/$slugDashId.$format";
        $realUrl        =
            $this->factory->getImageUrlGenerator()
                ->generateUrlWithExtension($this, $size, $format, UrlGeneratorInterface::ABSOLUTE_PATH);
        $realUrlPath    = parse_url($realUrl, PHP_URL_PATH);
        return $candidateUrl == $realUrlPath ? null : $this->getUrl($size);
    }


    #[\Override]
    public function getTitle(): ?string
    {
        $title = (string)parent::getTitle();
        $title = trim( preg_replace(static::REGEX_TITLE_FILE_EXTENSION, '', $title) );

        if( empty($title) ) {
            $title = 'image';
        }

        return $title;
    }


    public function getSlug() : ?string { return $this->factory->getImageUrlGenerator()->buildSlug($this); }

    public function getFormat() : ?ImageFormat { return $this->entity->getFormat(); }

    public function isAnimated() : bool { return $this->entity->isAnimated(); }

    public function canBeBuiltAnimated() : bool
    {
        return $this->isAnimated() && in_array($this->getFormat(), static::ANIMATED_BUILD_SOURCE_FORMATS, true);
    }

    public function isBuiltAnimated() : bool
    {
        return $this->canBeBuiltAnimated() && static::$buildFileExtension == static::ANIMATED_BUILD_FORMAT;
    }

    public function getTempOrder() : int { return $this->tempOrder; }

    public function setTempOrder(int $tempOrder) : static
    {
        $this->tempOrder = $tempOrder;
        return $this;
    }

    public function getWatermarkPosition() : WatermarkPosition { return $this->entity->getWatermarkPosition(); }


    /**
     * When ImagesDelete removes this orphan if no article uses it by then: DELETE_ORPHANS_AFTER_MONTHS after it lost its
     * last article (ImageRepository::getToDelete()), at its first run after that (every 3 hours). An orphan the last
     * run hasn't dated yet lost it in the last 3 hours: its months start now
     */
    public function getOrphanDeletionDate() : DateTimeImmutable
    {
        return
            ( $this->entity->getOrphanedAt() ?? now() )
                ->modify('+' . ImageRepository::DELETE_ORPHANS_AFTER_MONTHS . ' months');
    }


    // /immagini/orfane shows it in red: it goes within 30 days
    public function isOrphanDeletionSoon() : bool { return $this->getOrphanDeletionDate() < now('+30 days'); }

    // its date has passed: the next ImagesDelete run removes it ("a breve" on /immagini/orfane)
    public function isOrphanDeletionDue() : bool { return $this->getOrphanDeletionDate() <= now(); }
}
