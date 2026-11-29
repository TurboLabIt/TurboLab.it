<?php
namespace App\Enum;

use App\Exception\InvalidEnumException;


// the formats the images are built (served) in, from best to worst: Image::getClientSupportedBestFormat() takes the
// first one the client accepts. The extension of the image URLs and of the cached files, which nginx serves by name
enum ImageBuildFormat : string
{
    case AVIF   = 'avif';
    case WEBP   = 'webp';
    case PNG    = 'png';
    case JPG    = 'jpg';


    // the format a request asks for (the extension of an image URL): one the images aren't built in gets the exception
    // Image::setBuildFormat() always threw
    public static function fromInput(string $format) : self
    {
        return self::tryFrom($format) ?? throw new InvalidEnumException("Invalid format for image building!");
    }
}
