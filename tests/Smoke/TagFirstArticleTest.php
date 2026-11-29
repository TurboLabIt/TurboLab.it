<?php
namespace App\Tests\Smoke;

use App\Enum\ImageSize;
use App\Service\Cms\Tag;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;


/**
 * The image of a tag page (og:image) is the spotlight of its first article, from Tag::getFirstArticle(). It read the
 * articles getArticles() had loaded, and called first() on null when nothing had: TagController loads them first, any
 * other caller got an Error
 */
class TagFirstArticleTest extends BaseT
{
    // 👀 https://turbolab.it/windows-10
    #[TestWith([Tag::ID_WINDOWS])]
    // 👀 https://turbolab.it/tag-12600
    #[TestWith([Tag::ID_TEST_NO_ARTICLES])]
    public function testTheImageNeedsNoArticlesLoadedFirst(int $tagId) : void
    {
        $firstArticle   = static::getTag($tagId)->getArticles()->first();
        $expectedUrl    =
            $firstArticle?->getSpotlightOrDefaultMetaUrl(ImageSize::MAX) ??
                static::getFactory()->createDefaultSpotlight()->getMetaUrl(ImageSize::MAX);

        $this->assertSame($expectedUrl, static::getTag($tagId)->getSpotlightOrDefaultMetaUrlFromArticles(ImageSize::MAX));
    }


    // the tag page loads its articles first: its image is the first of the page shown, at no extra query
    public function testTheFirstArticleIsTheFirstOfThePageLoaded() : void
    {
        $tag        = static::getTag(Tag::ID_WINDOWS);
        $articles   = $tag->getArticles(2);

        $queriesBefore = $this->countQueries();
        $this->assertSame($articles->first(), $tag->getFirstArticle());
        $this->assertSame($queriesBefore, $this->countQueries(), "The first article of the page loaded takes no query");
    }


    // called first, it loads the first page for itself: kept, that page is what getArticles() would return for any page
    public function testTheFirstArticleOnItsOwnLeavesThePageToLoad() : void
    {
        $tag            = static::getTag(Tag::ID_WINDOWS);
        $firstArticleId = $tag->getFirstArticle()?->getId();

        $this->assertNotNull($firstArticleId, "Fixture: the tag has no articles");
        $this->assertSame(static::getTag(Tag::ID_WINDOWS)->getArticles()->first()?->getId(), $firstArticleId);

        $secondPage = $tag->getArticles(2);
        $this->assertNotContains($firstArticleId, array_keys( $secondPage->getAll() ), "getArticles(2) must load page 2");
        $this->assertSame($secondPage->first(), $tag->getFirstArticle(), "Once a page is loaded, the first article is its own");
    }


    protected function countQueries() : int
    {
        $debugDataHolder = static::getService('doctrine.debug_data_holder');
        if( !$debugDataHolder instanceof DebugDataHolder ) {
            $this->fail("The queries can't be counted: no DebugDataHolder");
        }

        return array_sum( array_map(count(...), $debugDataHolder->getData()) );
    }
}
