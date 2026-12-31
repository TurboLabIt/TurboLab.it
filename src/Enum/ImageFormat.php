<?php
namespace App\Enum;

use App\Exception\InvalidEnumException;


// the format an original is stored in (image.format). The formats the images are built in are ImageBuildFormat
enum ImageFormat : string
{
    case AVIF   = 'avif';
    case WEBP   = 'webp';
    case PNG    = 'png';
    case JPG    = 'jpg';
    // upload-only, never an ImageBuildFormat: GD reads just its first frame. An animated GIF is built as an animated
    // WebP, or as a still of its first frame in the other formats (Image::canBeBuiltAnimated())
    case GIF    = 'gif';


    // the format Symfony guesses from an uploaded file's content: one that is no format of ours gets the exception the
    // setter always threw
    public static function fromInput(string $format) : self
    {
        return
            self::tryFrom($format) ??
                throw new InvalidEnumException(
                    "Formato dell'immagine non supportato. Sono ammessi: " . implode(', ', array_column(self::cases(), 'value'))
                );
    }
}
