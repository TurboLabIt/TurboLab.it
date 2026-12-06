<?php
namespace App\Tests\Smoke;

use App\Service\Cms\Tag;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;


class TagTest extends BaseT
{
    use TagTitleCheckerTrait;

    protected static array $arrTestTags;


    public function testingPlayground() : void
    {
        // 👀 https://turbolab.it/universita-1309
        $tag = static::getTag(1309);
        $url = $tag->getUrl();

        $crawler = $this->fetchDomNode($url);
        $this->tagTitleAsH1Checker($tag, $crawler);
    }


    public function testAppTagPage0Or1() : void
    {
        $realTagUrl = $this->generateUrl() . "windows-10";

        // 👀 https://turbolab.it/windows-10/0
        // 👀 https://turbolab.it/windows-10/1

        foreach([0, 1] as $pageNum) {
            $this->expectRedirect("$realTagUrl/$pageNum", $realTagUrl);
        }
    }


    public function testAppTagLegacy() : void
    {
        $realTagUrl = $this->generateUrl() . "windows-10";

        // 👀 https://turbolab.it/tag/windows
        // 👀 https://turbolab.it/tag/windows/

        $this->expectRedirect("/tag/windows", $realTagUrl);
        $this->expectRedirect("/tag/windows/", $realTagUrl);

        // 👀 https://turbolab.it/tag/windows/0
        // 👀 https://turbolab.it/tag/windows/1

        foreach([0, 1] as $pageNum) {
            $this->expectRedirect("/tag/windows/$pageNum", $realTagUrl);
        }
    }


    // 👀 https://turbolab.it/turbolab.it-1
    #[TestWith(["id" => 1, "tagTitle" => "TurboLab.it"])]
    // 👀 https://turbolab.it/windows-10
    #[TestWith(["id" => 10, "tagTitle" => "Windows"])]
    public function testSpecialTags(int $id, string $tagTitle) : void
    {
        $tag = static::getTag($id);
        $url = $tag->getUrl();

        $wrongTagUrl = "/wrong-tag-slug-$id";
        $this->expectRedirect($wrongTagUrl, $url);

        $crawler = $this->fetchDomNode($url);

        // H1
        $this->tagTitleAsH1Checker($tag, $crawler, "$tagTitle: articoli, guide e news");

        // H2
        $crawler = $this->fetchDomNode($url, 'body');
        $H2s = $crawler->filter('h2');
        $countH2 = $H2s->count();
        $this->assertGreaterThan(24, $countH2);

        $totalPageNum = static::calculateExpectedTotalPages( $tag->getArticles()->countTotalBeforePagination() );

        $this
            ->internalLinksChecker($crawler)
            ->internalImagesChecker($crawler)
            ->internalPaginatorChecker($url, $totalPageNum);
    }


    public function testNoArticlesTag() : void
    {
        $tag = static::getTag(Tag::ID_TEST_NO_ARTICLES);
        $url = $tag->getUrl();

        $crawler = $this->fetchDomNode($url);

        // H1
        $this->tagTitleAsH1Checker(
            $tag, $crawler,
            'Tli Test Tag | @ &amp; òàùèéì # § |!"£$%&amp;/()=?^ &lt; &gt; "double-quoted" \'single Quoted\' \ / | » Fine: articoli, guide e news'
        );

        $html = $this->fetchHtml($url);
        $this->assertStringContainsString('nessun articolo trovato', $html);

        // so it's not in the sitemap either: TagRepository::findForSitemap()
        $this->assertSame('noindex,follow', trim( (string)$crawler->filter('meta[name="robots"]')->attr('content') ));
    }


    public function test404() : void
    {
        // 👀 https://turbolab.it/turbolab.it-9999
        $this->expect404('/turbolab.it-9999');
    }


    public static function latestArticlesTagsProvider() : array
    {
        if( empty(static::$arrTestTags) ) {

            $latestArticles = static::getArticleCollection()->loadLatestPublished();

            $arrTags = [];
            foreach($latestArticles as $article) {

                $tags = $article->getTags();
                foreach($tags as $tag) {

                    $tagId = $tag->getId();
                    $arrTags[$tagId] = $tag;
                }
            }

            static::$arrTestTags = self::repackDataProviderArray($arrTags);
        }

        return static::$arrTestTags;
    }


    #[DataProvider('latestArticlesTagsProvider')]
    public function testOpenLatestArticlesTags(Tag $tag) : void
    {
        static::$client = null;

        $url = $tag->getUrl();
        $assertFailureMessage = "Failing URL: $url";
        $this->assertStringEndsWith("-" . $tag->getId(), $url, $assertFailureMessage);

        $crawler = $this->fetchDomNode($url);

        $this->tagTitleAsH1Checker($tag, $crawler);
    }


    public function testMetaDescription() : void
    {
        $tag = static::getTag(Tag::ID_WINDOWS);
        // in memory only: nothing the test sets can ever be saved
        static::getEntityManager()->detach( $tag->getEntity() );

        $tag->getEntity()->setAbstract(null);
        $generic = $tag->getMetaDescription();
        $this->assertStringStartsWith($tag->getNavTitle() . ': ', $generic, "A tag with no description of its own (tag.abstract) has a generic one");
        $this->assertGreaterThan(120, mb_strlen($generic), "Bing reports a short description");
        $this->assertSame("$generic Pagina 2.", $tag->getMetaDescription(2));

        $tag->getEntity()->setAbstract('Guide e soluzioni per Windows.');
        $this->assertSame('Guide e soluzioni per Windows.', $tag->getMetaDescription(1));
        $this->assertSame('Guide e soluzioni per Windows. Pagina 3.', $tag->getMetaDescription(3), "Each page of the list must have its own");
    }


    public function testThePageCarriesItsDescription() : void
    {
        $tag = static::getTag(Tag::ID_WINDOWS);

        foreach([1, 2] as $page) {

            $url    = $tag->getUrl($page);
            $head   = $this->fetchDomNode($url, 'head');

            foreach(['meta[name="description"]', 'meta[property="og:description"]'] as $selector) {
                $this->assertSame($tag->getMetaDescription($page), $head->filter($selector)->attr('content'), "Wrong $selector on $url");
            }
        }
    }
}
