<?php
namespace App\Tests\Smoke;

use App\Exception\YouTubeException;
use App\Service\Newsletter;
use App\Service\YouTubeChannelApi;
use App\Tests\BaseT;
use Symfony\Component\HttpFoundation\Response;


/**
 * When YouTube doesn't answer and no answer of its is stored, YouTubeChannelApi::getLatestVideos() throws, with
 * YouTube's own status (403 when the quota is over): the homepage answered with that status instead of the page, and
 * the newsletter stopped. Both go out without their videos. Nothing reaches YouTube here: a kernel of each test's own
 * has a YouTube that always fails
 */
class YouTubeFailureTest extends BaseT
{
    public function testTheHomepageGoesOutWithoutItsVideos() : void
    {
        $this->bootWithYouTubeFailing();

        $crawler    = $this->browse( $this->generateUrl() );
        $response   = static::$client->getResponse();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), "The homepage must not answer YouTube's error");
        $this->assertCount(0, $crawler->filter('#tli-youtube-video-player'), "A video player with no videos");
        $this->assertGreaterThan(0, $crawler->filter('a[href*="/"]')->count());
    }


    public function testTheNewsletterGoesOutWithoutItsVideos() : void
    {
        $this->bootWithYouTubeFailing();

        $newsletter = static::getService(Newsletter::class);
        $this->assertInstanceOf(Newsletter::class, $newsletter);

        // the web copy, built and not saved: the e-mail and the page take the same Videos
        $body = (string)$newsletter->loadContent()->loadRecipients()->saveOnTheWeb(false)?->getBody();

        $this->assertStringContainsString('Ultimo video', $body);
        $this->assertStringNotContainsStringIgnoringCase('youtube', $body, "A video in a newsletter that has none");
    }


    private function bootWithYouTubeFailing() : void
    {
        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');

        $youTube = $this->createStub(YouTubeChannelApi::class);
        $youTube
            ->method('getLatestVideos')
            ->willThrowException(
                new YouTubeException(Response::HTTP_FORBIDDEN, '{"error": {"code": 403, "message": "quotaExceeded"}}')
            );

        // before anything builds the real one: the homepage and the newsletter get this
        static::getContainer()->set(YouTubeChannelApi::class, $youTube);
    }
}
