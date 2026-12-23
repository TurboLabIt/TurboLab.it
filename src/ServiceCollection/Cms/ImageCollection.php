<?php
namespace App\ServiceCollection\Cms;

use App\Entity\Cms\Image as ImageEntity;
use App\Enum\ImageFormat;
use App\Enum\WatermarkPosition;
use App\Service\Cms\Image;
use App\Service\Cms\Image as ImageService;


/**
 * @link https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md
 */
class ImageCollection extends BaseImageCollection
{
    public function get404() : ImageService
    {
        $entity =
            new ImageEntity()
                ->setId(Image::ID_404)
                ->setFormat(ImageFormat::PNG)
                ->setWatermarkPosition(WatermarkPosition::DISABLED);

        return $this->createService($entity);
    }


    public function loadByHash(array|int $hashes) : static
    {
        $hashes = is_array($hashes) ? $hashes : [$hashes];
        $arrEntities = $this->getRepository()->getByHash($hashes);
        return $this->setEntities($arrEntities);
    }


    public function loadOrphans() : static
    {
        $arrEntities = $this->getRepository()->getOrphans();
        return $this->setEntities($arrEntities);
    }


    #[\Override]
    public function get(mixed $key) : ?ImageService { return parent::get($key); }
}
