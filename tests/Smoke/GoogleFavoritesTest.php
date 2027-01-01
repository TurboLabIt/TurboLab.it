<?php
namespace App\Tests\Smoke;

use App\Service\Cms\Article;
use App\Service\FrontendHelper;
use App\Tests\BaseT;


/**
 * The box "Aggiungi TurboLab.it ai preferiti di Google", right above the text of a published article
 * (docs/social-network-sharing.md): UnpublishedArticleTest checks that the others don't have it. The button's id must
 * stay: nothing else tells Analytics the clicks on this one from those on the same link in "Seguici" and in the footer
 */
class GoogleFavoritesTest extends BaseT
{
    private const string BUTTON = 'a#tli-google-favorites';


    public function testAPublishedArticleHasTheBoxAboveItsText() : void
    {
        $url    = static::getArticle(Article::ID_QUALITY_TEST)->getUrl();
        $page   = $this->fetchDomNode($url);

        $button = $page->filter(self::BUTTON);
        $this->assertCount(1, $button, "The button is missing, or there is more than one, on $url");

        $link = static::getService(FrontendHelper::class)->getFollowUsLinks()['google'];
        $this->assertSame($link['url'], $button->attr('href'));
        $this->assertSame('Aggiungi ai preferiti', trim($button->text()), "Google asks for these words");

        $box = $button->closest('[data-nosnippet]');
        $this->assertNotNull($box, "The box's text could end up in Google's results ($url)");

        // the button alone doesn't say what it is for
        $texts = $box->filter('p');
        $this->assertCount(2, $texts, "The box must have its title and its explanation on $url");
        $this->assertSame($link['name'], trim($texts->first()->text()));
        $this->assertNotEmpty(trim($texts->last()->text()));

        $this->assertNull($button->closest('#tli-article-body'), "The box isn't part of the article's text ($url)");
        $this->assertSame('tli-article-body', $box->nextAll()->first()->attr('id'), "The box must be right above the text on $url");
    }
}
