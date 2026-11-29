<?php
namespace App\Service\Cms;

use App\Enum\ImageBuildFormat;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function Symfony\Component\Clock\now;


class ImageUrlGenerator extends UrlGenerator
{
    // $format null: the best one the client supports
    public function generateUrl(Image $image, string $size, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL, ?ImageBuildFormat $format = null) : string
    {
        return $this->generateUrlWithExtension($image, $size, $format?->value, $urlType);
    }


    // any extension, even one that is no format: Image::checkRealUrl() rebuilds the address of a request with it, to
    // compare the two. Null: the best format the client supports
    public function generateUrlWithExtension(Image $image, string $size, ?string $extension, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        $arrParams = [
            "size"              => $size,
            "imageFolderMod"    => $image->getFolderMod(),
            "slugDashId"        => $image->getSlug() . "-" . $image->getId(),
            "format"            => $extension ?? Image::getClientSupportedBestFormat()->value,
        ];

        // Cache-bust only the body-size variant of recently-edited images: the browser caches
        // images for one year, so without this an editor-side change (e.g. watermark position)
        // would stay invisible after a refresh. The buster drops off one year past updatedAt,
        // when any cached copy would have expired anyway.
        $entity     = $image->getEntity();
        $updatedAt  = $entity->getUpdatedAt();
        $createdAt  = $entity->getCreatedAt();

        if(
            $size === Image::SIZE_REG &&
            $updatedAt > $createdAt &&
            $updatedAt > now('-1 year')
        ) {
            $arrParams["v"] = $updatedAt->getTimestamp();
        }

        return $this->symfonyUrlGenerator->generate('app_image', $arrParams, $urlType);
    }


    public function generateShortUrl(Image $image, string $size = Image::SIZE_MAX, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        return
            $this->symfonyUrlGenerator->generate('app_image_shorturl', [
                "id"    => $image->getId(),
                "size"  => $size
            ], $urlType);
    }
}
