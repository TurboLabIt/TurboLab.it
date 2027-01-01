<?php
namespace App\Tests\Smoke;

use App\Service\Cms\Article;
use App\Service\FrontendHelper;
use App\Tests\BaseT;


/**
 * "Aggiungi TurboLab.it ai preferiti di Google", right above the text of a published article (docs/social-network-sharing.md):
 * UnpublishedArticleTest checks that the others don't have it. The id must stay: nothing else tells Analytics the clicks
 * on this one from those on the same link in "Seguici" and in the footer
 */
class GoogleFavoritesTest extends BaseT
{
    private const string BUTTON = 'a#tli-google-favorites';


    public function testAPublishedArticleHasTheButtonAboveItsText() : void
    {
        $url    = static::getArticle(Article::ID_QUALITY_TEST)->getUrl();
        $page   = $this->fetchDomNode($url);

        $button = $page->filter(self::BUTTON);
        $this->assertCount(1, $button, "The button is missing, or there is more than one, on $url");

        $link = static::getService(FrontendHelper::class)->getFollowUsLinks()['google'];
        $this->assertSame($link['url'], $button->attr('href'));
        $this->assertSame($link['name'], trim($button->text()));

        $this->assertNotNull($button->closest('[data-nosnippet]'), "The button's text could end up in Google's results ($url)");
        $this->assertNull($button->closest('#tli-article-body'), "The button isn't part of the article's text ($url)");
        $this->assertSame('tli-article-body', $button->closest('[data-nosnippet]')->nextAll()->first()->attr('id'),
            "The button must be right above the text on $url");
    }
}
