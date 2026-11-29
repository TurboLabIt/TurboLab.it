<?php
namespace App\Service\Cms;

use App\Service\HtmlProcessorBase;
use App\Service\StopWords;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;


class UrlGenerator
{
    const array INTERNAL_DOMAINS = ['localhost', 'dev0.turbolab.it', 'next.turbolab.it', 'turbolab.it'];
    const string DEFAULT_TAG_SLUG_DASH_ID = "pc-642";

    protected AsciiSlugger $slugger;


    public function __construct(protected StopWords $stopWords, protected UrlGeneratorInterface $symfonyUrlGenerator)
    {
        $this->slugger = new AsciiSlugger();
    }


    public function buildSlug(BaseCmsService $service) : string
    {
        $title = $service->getTitle();
        return $this->slugify($title);
    }


    protected function buildSlugDashIdString(BaseCmsService $service) : string
    {
        return $this->buildSlug($service) . "-" . $service->getId();
    }


    public function slugify(?string $text) : string
    {
        $slug   = strip_tags( (string)$text );
        $slug   = HtmlProcessorBase::decode($slug);

        // special handling
        $arrSpecials = [
          'o&o' => 'oo'
        ];

        $slug   = str_ireplace( array_keys($arrSpecials), $arrSpecials, $slug );

        $slug   = $this->stopWords->removeFromSting($slug);
        $slug   = $this->slugger->slug($slug);
        $slug   = mb_strtolower($slug);

        // replace two or more consecutive dashes with one
        $slug   = preg_replace('/-{2,}/', '-', $slug);

        //
        $arrReplaceMap = [
            'turbolab-it' => 'turbolab.it'
        ];

        return str_ireplace(array_keys($arrReplaceMap), $arrReplaceMap, $slug);
    }


    public function isInternalUrl(string $urlCandidate) : bool
    {
        $arrUrlComponents = parse_url($urlCandidate);
        $urlDomain = $arrUrlComponents["host"] ?? null;

        if( empty($urlDomain) ) {
            return true;
        }

        // a host has no case, and "www." is the same site: www.turbolab.it answers with a 301 to turbolab.it
        $urlDomain = preg_replace('/^www\./', '', mb_strtolower($urlDomain));
        return in_array($urlDomain, static::INTERNAL_DOMAINS);
    }


    protected function removeDomainFromUrl(string $url) : ?string
    {
        $arrUrlComponents = parse_url($url);
        return $arrUrlComponents["path"] ?? null;
    }


    // the path a link leads to: "." and ".." resolved, as the browser does (RFC 3986); a "/" at the end makes no
    // difference ("/scarica/5/" answers with a 301 to "/scarica/5"), nor a repeated one. A relative path ("5", "../5")
    // depends on the page it's on: it's left as it is
    protected function normalizePath(?string $path) : ?string
    {
        if( $path === null || !str_starts_with($path, '/') ) {
            return $path;
        }

        $arrSegments = [];
        foreach( explode('/', $path) as $segment ) {

            if( $segment === '.' ) {
                continue;
            }

            if( $segment === '..' ) {
                array_pop($arrSegments);
                continue;
            }

            $arrSegments[] = $segment;
        }

        $arrSegments = array_filter($arrSegments, fn($segment) => $segment !== '');
        return '/' . implode('/', $arrSegments);
    }
}
