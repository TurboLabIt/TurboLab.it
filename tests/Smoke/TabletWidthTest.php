<?php
namespace App\Tests\Smoke;

use App\Tests\BaseT;


/**
 * On a tablet held upright (576-991 px) Bootstrap fixes the container at 540 px, then 720: at 720 px wide, a common size,
 * the page was a column with 90 px of nothing on each side (found by Zane on 2026-12-16). app.css lets the container fill
 * the screen there. The cards of the homepage and of the listings then get wider than their picture's fixed 250 px can
 * take, and it lost its top and bottom: mosaic-and-slider.css makes its height follow the width.
 *
 * How it looks, only a browser can tell: the tli-browser-test skill.
 */
class TabletWidthTest extends BaseT
{
    private const string TABLET = '/@media\s*\(\s*min-width\s*:\s*576px\s*\)\s*and\s*\(\s*max-width\s*:\s*991\.98px\s*\)\s*\{\s*';


    public function testTheContainerFillsATablet() : void
    {
        $url = static::getArticleWithAds()->getUrl();
        $css = $this->fetchStyles($url);

        // not assertMatchesRegularExpression(): when it fails, it prints the whole stylesheet
        preg_match(self::TABLET . '\.container\s*\{\s*max-width\s*:\s*100%/', $css, $arrOurs, PREG_OFFSET_CAPTURE);
        $this->assertNotEmpty($arrOurs,
            "Between 576 and 991 px the container must fill the screen, or a tablet shows empty bands at the sides ($url)");

        $bootstrapsLast = strrpos($css, 'max-width:720px');
        $this->assertIsInt($bootstrapsLast, "Bootstrap's 720 px container is gone: is our rule still needed?");
        $this->assertGreaterThan($bootstrapsLast, $arrOurs[0][1],
            "Our rule must come after Bootstrap's, which has the same specificity ($url)");
    }


    public function testTheCardsPicturesFollowTheirWidthOnATablet() : void
    {
        foreach([$this->generateUrl(), $this->generateUrl('app_news')] as $url) {

            preg_match(self::TABLET . '\.tli-uniform-slider-image\s*\{([^}]*)\}/', $this->fetchStyles($url), $arrRule);
            $this->assertNotEmpty($arrRule, "Between 576 and 991 px the cards' pictures need a rule of their own on $url");

            // the production build writes 2/1 as 2
            $declarations = preg_replace(['/\s+/', '/aspect-ratio:2(?=;|$)/'], ['', 'aspect-ratio:2/1'], $arrRule[1]);
            foreach(['height:auto!important', 'aspect-ratio:2/1', 'min-height:250px'] as $declaration) {
                $this->assertStringContainsString($declaration, $declarations,
                    "A card as wide as a tablet would cut its picture's top and bottom on $url");
            }
        }
    }
}
