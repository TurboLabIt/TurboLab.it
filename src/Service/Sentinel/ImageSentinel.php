<?php
namespace App\Service\Sentinel;

use App\Service\Cms\Image;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;


class ImageSentinel extends BaseSentinel
{
    protected Image $image;


    public function setImage(Image $image) : static
    {
        $this->image = $image;
        return $this;
    }


    public function canEdit(?Image $image = null) : bool
    {
        $image          ??= $this->image;
        $currentUser    = $this->getCurrentUser();

        if( empty($currentUser?->getId()) ) {
            return false;
        }

        return $currentUser->isEditor() || $image->isAuthor($this->getCurrentUser());
    }


    public function canDelete(?Image $image = null) : bool { return $this->canEdit($image); }


    public function enforceCanEdit(?Image $image = null, string $errorMessage = "Non hai i permessi per modificare questa immagine") : static
    {
        $image ??= $this->image;

        if( empty( $this->canEdit($image) ) ) {
            throw new AccessDeniedException($errorMessage);
        }

        return $this;
    }


    public function enforceCanDelete(?Image $image = null, string $errorMessage = "Non hai i permessi per eliminare questa immagine") : static
    {
        $image ??= $this->image;

        if( empty( $this->canDelete($image) ) ) {
            throw new AccessDeniedException($errorMessage);
        }

        return $this;
    }
}
