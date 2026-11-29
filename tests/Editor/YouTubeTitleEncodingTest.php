<?php
namespace App\Tests\Editor;

use App\Command\ShareOnSocialCommand;
use App\Service\YouTubeChannelApi;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use stdClass;
use Symfony\Component\DomCrawler\Crawler;
use TurboLabIt\MessengersBundle\TelegramMessenger;


/**
 * The YouTube playlistItems API returns snippet.title raw, as the description, and YouTubeChannelApi passes it on
 * as-is: every consumer escapes it once, Twig on the homepage video player and in the newsletter, the #29 escaping in
 * ShareOnSocialCommand in the Telegram post. The search API, which gave the list until 2026-11, returned the title
 * HTML-escaped (&quot; &#39; &amp;), and the title was decoded first: on a raw one, decoding would turn an entity
 * the title spells out (&nbsp;) into the character. Before that decoding, the Telegram post read
 * `NON SI CHIAMA &quot;CHIAVETTA USB&quot;!`.
 *
 * @see \App\Service\YouTubeChannelApi::parseLatestVideosResponse()
 */
class YouTubeTitleEncodingTest extends BaseT
{
    public static function titleProvider() : array
    {
        return [
            // snippet.title, as playlistItems returns it (the first two are on the channel) => the title the reader must see
            'double quotes' => [
                '🤣 NON SI CHIAMA "CHIAVETTA USB"!',
                '🤣 NON SI CHIAMA "CHIAVETTA USB"!'
            ],
            'apostrophe and quotes' => [
                'BITCOIN, IDENTITA\' SVELATA: riassunto documentario "Money Electric: The Bitcoin Mystery"',
                'BITCOIN, IDENTITA\' SVELATA: riassunto documentario "Money Electric: The Bitcoin Mystery"'
            ],
            'ampersand' => [
                'PC & SMARTPHONE: OFFERTE #blackfriday',
                'PC & SMARTPHONE: OFFERTE #blackfriday'
            ],
            'an entity in the title stays literal text' => [
                'COS\'È &nbsp; IN HTML',
                'COS\'È &nbsp; IN HTML'
            ],
        ];
    }


    /** Runs a playlistItems API response through the real parser, like getLatestVideos() does. */
    private function parseVideo(string $apiTitle) : stdClass
    {
        $playlistItemsResponse = [
            'kind'  => 'youtube#playlistItemListResponse',
            'items' => [[
                'kind'      => 'youtube#playlistItem',
                // the playlist item's own ID, not the video's
                'id'        => base64_encode('UUN9OxgJOiWndD0iEjrnXowg.l84HVIR_E3s'),
                'snippet'   => [
                    'publishedAt'   => '2023-02-23T10:00:33Z',
                    'title'         => $apiTitle,
                    'description'   => 'Per parlare con gli altri, che termine usate?',
                    'thumbnails'    => [
                        'medium'    => ['url' => 'https://i.ytimg.com/vi/l84HVIR_E3s/mqdefault.jpg'],
                        'high'      => ['url' => 'https://i.ytimg.com/vi/l84HVIR_E3s/hqdefault.jpg']
                    ],
                    'playlistId'    => 'UUN9OxgJOiWndD0iEjrnXowg',
                    'position'      => 0,
                    'resourceId'    => ['kind' => 'youtube#video', 'videoId' => 'l84HVIR_E3s']
                ],
                'contentDetails'    => ['videoId' => 'l84HVIR_E3s', 'videoPublishedAt' => '2023-02-23T10:00:33Z'],
                'status'            => ['privacyStatus' => 'public']
            ]]
        ];

        $arrVideos =
            new ReflectionMethod(YouTubeChannelApi::class, 'parseLatestVideosResponse')
                ->invoke(static::getService(YouTubeChannelApi::class), json_encode($playlistItemsResponse));

        $this->assertCount(1, $arrVideos);
        return array_first($arrVideos);
    }


    /** What a reader sees once Telegram, or the browser, has parsed the HTML. */
    private function renderedText(string $html) : string
        { return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'); }


    #[DataProvider('titleProvider')]
    public function testTitleIsPassedOnAsItIs(string $apiTitle, string $expectedTitle) : void
    {
        $this->assertSame($expectedTitle, $this->parseVideo($apiTitle)->title);
    }


    #[DataProvider('titleProvider')]
    public function testTelegramPostShowsTheTitle(string $apiTitle, string $expectedTitle) : void
    {
        $video = $this->parseVideo($apiTitle);

        $composed =
            new ReflectionMethod(ShareOnSocialCommand::class, 'buildTelegramArticleMessageHtml')
                ->invoke(static::getService(ShareOnSocialCommand::class), '📺', $video->url, $video->title);

        // messageEncoder() is the final transform sendMessage() applies before POSTing
        $sent =
            new ReflectionMethod(TelegramMessenger::class, 'messageEncoder')
                ->invoke(static::getService(TelegramMessenger::class), $composed);

        $this->assertSame("📺 $expectedTitle", $this->renderedText($sent));
    }


    #[DataProvider('titleProvider')]
    public function testHomepageVideoPlayerShowsTheTitle(string $apiTitle, string $expectedTitle) : void
    {
        $html =
            static::getTwig()->render('home/video-player.html.twig', [
                'Videos' => [ $this->parseVideo($apiTitle) ]
            ]);

        $crawler = new Crawler($html);
        $this->assertSame($expectedTitle, $crawler->filter('#tli-youtube-video-player .title')->text());
        $this->assertSame($expectedTitle, $crawler->filter('.tli-video-thumb-title')->text());
    }
}
