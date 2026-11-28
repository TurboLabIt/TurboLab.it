<?php
namespace App\Trait;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;


trait AdsableEntityTrait
{
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    protected bool $showAds = true;

    public function showAds() : bool { return $this->showAds; }

    public function setShowAds(bool $showAds) : static
    {
        $this->showAds = $showAds;
        return $this;
    }
}
