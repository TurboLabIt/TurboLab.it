<?php
namespace App\Enum;


// the sizes the images are built in: the first segment of an image URL (/immagini/reg/...) and a folder of the cache,
// whose files nginx serves by name. Each one is a box the image is fitted into, never upscaled
enum ImageSize : string
{
    case MIN    = 'min';
    case MED    = 'med';
    case REG    = 'reg';
    case MAX    = 'max';

    // the Twig global ImageSizes: templates name a size by its value (ImageSizes.reg)
    const array BY_VALUE = [
        self::MIN->value    => self::MIN,
        self::MED->value    => self::MED,
        self::REG->value    => self::REG,
        self::MAX->value    => self::MAX,
    ];


    public function getWidth() : int
    {
        return match($this) {
            self::MIN   => 178,
            self::MED   => 440,
            self::REG   => 960,
            self::MAX   => 1920,
        };
    }


    public function getHeight() : int
    {
        return match($this) {
            self::MIN   => 100,
            self::MED   => 250,
            self::REG   => 810,
            self::MAX   => 1080,
        };
    }


    // the thumbnail never carries the watermark; the other sizes do, when the image is big enough for it
    // (Image::MIN_WATERMARKABLE_SIZES)
    public function isWatermarkable() : bool { return $this !== self::MIN; }
}
