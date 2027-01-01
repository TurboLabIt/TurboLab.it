<?php
namespace App\Tests\Smoke;

use App\Tests\BaseT;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;


/**
 * Two layout shifts every desktop reader got, measured on dev0 with the ads blocked (2026-12-06):
 *
 * - the side column's images (parts/column-articles.html.twig) had no size until they arrived, so the first card grew
 *   and pushed the others down: CLS 0.03-0.06 on every article page. They carry the width and height of the image they
 *   show (Image::getBuildDimensions()), and article.css lets the height follow the width;
 * - the menu's links get 16px, and those with a dropdown a 5px right padding, from the classes stellarnav adds when its
 *   script runs, after the first paint (.light, .desktop): until then the items were narrower and moved, and one of them
 *   wrapped into the next row: 0.03 between 992 and 1399 px with Arial's metrics, 0.5-0.7 from 1400 px with a font as
 *   wide as DejaVu Sans. app.css gives the links those sizes from the start.
 *
 * The menubar also reserves the desktop menu's height before it's built (app.css: one row, two where it wraps, between
 * 992 and 1399 px): a row is its links' padding and line-height, the same with any font. Below 992 px the script turns
 * the menu into a toggle, and stellarnav.css hides the menu until then only up to 768 px: on portrait tablets (769-991)
 * the whole menu showed and then collapsed, CLS ~0.05 (found on 2026-12-11). app.css hides it there too.
 *
 * What a browser does with them, CLS 0 from 320 to 1920 px, only a browser can tell: the tli-browser-test skill.
 */
class LayoutShiftGuardTest extends BaseT
{
    public function testSideColumnImagesCarryTheSizeTheyArriveWith() : void
    {
        $url    = static::getArticleWithAds()->getUrl();
        $images = $this->fetchDomNode($url, '.sidebar_list .trending-news-thumb img');
        $this->assertGreaterThan(0, $images->count(), "The side column of $url shows no image");

        $arrImages = $images->each(fn(Crawler $img) => [(string)$img->attr('src'), (int)$img->attr('width'), (int)$img->attr('height')]);

        foreach($arrImages as [$src, $width, $height]) {

            $this->assertGreaterThan(0, $width, "$src needs its width on $url");
            $this->assertGreaterThan(0, $height, "$src needs its height on $url");

            $this->browse($src);
            $response = static::$client->getResponse();
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), "Failing image: $src");

            $this->assertSame([$width, $height], array_slice(getimagesizefromstring((string)$response->getContent()), 0, 2),
                "$src must be as big as its width and height say on $url, or its card still grows when it arrives");
        }
    }


    public function testTheStylesheetHoldsTheGuards() : void
    {
        $url = static::getArticleWithAds()->getUrl();
        $css = $this->fetchStyles($url);

        $this->assertSame('auto', $this->getDeclaration($css, '.sidebar_list .trending-news-thumb img', 'height'),
            "The height of the side column's images must follow their width on $url, not their height attribute");

        $this->assertSame(
            $this->getDeclaration($css, '.stellarnav.light li a', 'font-size'),
            $this->getDeclaration($css, '.stellarnav > ul > li > a', 'font-size'),
            "The menu's links must have from the first paint the size stellarnav's .light gives them ($url)"
        );

        $this->assertSame(
            $this->getDeclaration($css, '.stellarnav.desktop li.has-sub a', 'padding-right'),
            $this->getDeclaration($css, '.stellarnav:not(.mobile) > ul > li.has-sub > a', 'padding-right'),
            "The menu's links with a dropdown must have from the first paint the padding stellarnav's .desktop gives them ($url)"
        );

        $link = '.stellarnav:not(.mobile) > ul > li > a';
        $row  = array_sum(array_map(
            fn(string $property) => $this->getPixels($this->getDeclaration($css, $link, $property)),
            ['padding-top', 'line-height', 'padding-bottom']
        ));

        $arrReserved = array_map($this->getPixels(...), $this->getDeclarations($css, '.header-menubar', 'min-height'));
        $this->assertContains($row, $arrReserved, "The menubar must reserve one row of the desktop menu, $row px ($url)");
        $this->assertContains(2 * $row, $arrReserved,
            "The menubar must reserve two rows of the desktop menu, " . 2 * $row . " px, where it wraps ($url)");

        $hideUntilScript =
            '/@media\s*\(\s*max-width\s*:\s*991\.98px\s*\)\s*\{\s*' .
            $this->getSelectorRegex('.stellarnav:not(.mobile):not(.desktop) > ul') . '\s*\{\s*display\s*:\s*none\s*;?\s*\}/';

        $this->assertMatchesRegularExpression($hideUntilScript, $css,
            "Below 992 px, where stellarnav's script (breakpoint 991 in main.js) turns the menu into its toggle, " .
            "the menu must stay hidden until the script runs, or it shows whole and then collapses ($url)");
    }


    // the value the last rule for exactly that selector gives the property, as the cascade would (same specificity)
    private function getDeclaration(string $css, string $selector, string $property) : string
    {
        return array_last($this->getDeclarations($css, $selector, $property));
    }


    // the values every rule for exactly that selector gives the property, in source order, whatever its media query
    private function getDeclarations(string $css, string $selector, string $property) : array
    {
        preg_match_all('/(?:^|[{}]|\*\/)\s*' . $this->getSelectorRegex($selector) . '\s*\{([^}]*)\}/', $css, $arrRules);
        $this->assertNotEmpty($arrRules[1], "The stylesheet has no rule for $selector");

        $arrValues = [];
        foreach($arrRules[1] as $declarations) {

            if( preg_match('/(?:^|[;\s])' . preg_quote($property, '/') . '\s*:\s*([^;]+)/', $declarations, $arrDeclaration) ) {
                $arrValues[] = trim($arrDeclaration[1]);
            }
        }

        $this->assertNotEmpty($arrValues, "No rule for $selector sets $property");
        return $arrValues;
    }


    // the selector as the source writes it, or as the production build leaves it: no spaces around the >
    private function getSelectorRegex(string $selector) : string
    {
        return str_replace(' \> ', '\s*>\s*', preg_quote($selector, '/'));
    }


    private function getPixels(string $value) : int
    {
        $this->assertMatchesRegularExpression('/^\d+px$/', $value, "$value: the guard needs a height in px");
        return (int)$value;
    }
}
