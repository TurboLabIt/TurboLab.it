<?php
namespace App\Service\Cms;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


class FileUrlGenerator extends UrlGenerator
{
    public function generateUrl(File $file, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        return
            $this->symfonyUrlGenerator->generate('app_file', [
                "fileId" => $file->getId()
            ], $urlType);
    }


    public function isUrl(string $urlCandidate) : bool
    {
        if( !$this->isInternalUrl($urlCandidate) ) {
            return false;
        }

        $urlPath = $this->normalizePath( $this->removeDomainFromUrl($urlCandidate) );
        if( empty($urlPath) ) {
            return false;
        }

        $match = preg_match('/^\/scarica\/[1-9]+[0-9]*$/', $urlPath);
        return (bool)$match;
    }


    public function extractIdFromUrl(string $url) : ?int
    {
        // only a web address, absolute or relative, can be one: a magnet or ed2k link has no path to read
        if( preg_match('#^(https?://|/)#i', $url) !== 1 || !$this->isInternalUrl($url) ) {
            return null;
        }

        // the same address however it is written: "/scarica/123/", "/./scarica/123", "//scarica/123"
        $url = $this->normalizePath( $this->removeDomainFromUrl($url) ) ?? '';

        $arrMatches = [];
        $match = preg_match('/^\/scarica\/([1-9][0-9]*)$/', $url, $arrMatches);
        if( $match === 1 ) {
            return (int)array_last($arrMatches);
        }

        return null;
    }
}
