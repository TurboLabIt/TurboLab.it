<?php
namespace App\Tests\Smoke;

use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;


class HomeTest extends BaseT
{
    #[TestWith(['/home'])]
    #[TestWith(['/home/0'])]
    #[TestWith(['/home/1'])]
    public function testPaginationRedirectToHome(string $url) : void
    {
        $homeUrl = $this->generateUrl();
        $this->expectRedirect($url, $homeUrl);
    }


    public function testHomeH1() : void
    {
        $crawler = $this->fetchDomNode("/");
        $H1FromCrawler = $crawler->filter('body h1')->html();
        $this->assertNoLegacyEntities($H1FromCrawler);
        $this->assertSame("Guide PC, Windows, Linux, Android e Bitcoin", $H1FromCrawler, "Homepage H1 test failed");
    }


    public function testHomeH3s() : void
    {
        $crawler = $this->fetchDomNode("/", 'body');
        $H3s = $crawler->filter('h3');
        $countH3 = $H3s->count();
        $this->assertGreaterThan(24, $countH3);
    }


    public function testHomeLinks() : void
    {
        $crawler = $this->fetchDomNode("/", 'body');
        $this->internalLinksChecker($crawler);
    }


    public function testHomeImages() : void
    {
        $crawler = $this->fetchDomNode("/", 'body');
        $this->internalImagesChecker($crawler);
    }


    public function testHomePaginator() : void
    {
        $expectedTotalPages = static::calculateExpectedTotalPages(
            static::getArticleCollection()->loadLatestPublished()->countTotalBeforePagination()
        );

        $this->internalPaginatorChecker('/', $expectedTotalPages);
    }


    // the player is 1.3 MB of YouTube's files, screens down the page: with no src it loads nothing, and
    // youtube-integration.js loads it when the reader gets near it or picks a video. The template alone, with a made-up
    // video: whether the homepage has videos depends on YouTube (YouTubeFailureTest)
    public function testTheVideoPlayerWaitsForTheReader() : void
    {
        $video = (object)[
            'url'           => 'https://www.youtube.com/watch?v=tliTestVideo',
            'embedUrl'      => 'https://www.youtube-nocookie.com/embed/tliTestVideo?rel=0&enablejsapi=1',
            'title'         => 'Video di prova',
            'thumbnails'    => (object)['medium' => (object)['url' => 'https://i.ytimg.com/vi/tliTestVideo/mqdefault.jpg']]
        ];

        $twig = static::getContainer()->get(Environment::class);
        $this->assertInstanceOf(Environment::class, $twig);

        $player = new Crawler( $twig->render('home/video-player.html.twig', ['Videos' => [$video]]) )->filter('#tli-youtube-video-player');
        $iframe = $player->filter('iframe');
        $this->assertCount(1, $iframe);
        $this->assertNull($iframe->attr('src'), "The player must not load with the page");
        $this->assertSame($video->embedUrl, $iframe->attr('data-src'), "... but when the reader gets near it: youtube-integration.js reads its address here");

        $this->assertCount(1, $player->filter('noscript a[href="' . $video->url . '"]'), "Without JavaScript the player never loads: the video must be a link");
    }
}
