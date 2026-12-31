<?php
namespace App\Tests\ZZ_Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TurboLabIt\MessengersBundle\FacebookException;
use TurboLabIt\MessengersBundle\FacebookPageMessenger;


/**
 * What ShareOnSocial sends to Facebook: the package's own method, with the Graph API replaced by a MockHttpClient, so
 * nothing is posted
 */
class ShareOnFacebookTest extends TestCase
{
    const string PAGE_ID    = '100000000000001';
    const string TOKEN      = 'fake';
    const string POST_ID    = '100000000000001_200000000000002';

    // a video's address: the characters that would end the parameter, if the link weren't encoded
    const string URL        = 'https://www.youtube.com/watch?v=Share_On-FB&t=10s#test';

    protected array $arrRequests = [];


    public function testTheLinkGoesToThePageFeedOfTheDeclaredVersion() : void
    {
        $messenger  = $this->buildMessenger(new MockResponse(json_encode(['id' => static::POST_ID])));
        $postId     = $messenger->sendUrl(static::URL);

        $this->assertSame(static::POST_ID, $postId);
        $this->assertSame('https://www.facebook.com/' . static::POST_ID, $messenger->buildMessageUrl($postId));

        $this->assertCount(1, $this->arrRequests);
        $this->assertSame('POST', $this->arrRequests[0]['method']);

        // without a version, or with a wrong one, Facebook picks its own or answers "Unknown path components"
        $this->assertMatchesRegularExpression('/^v\d+\.\d+$/', FacebookPageMessenger::API_VERSION);

        [$endpoint, $query] = explode('?', $this->arrRequests[0]['url'], 2);
        $this->assertSame(
            'https://graph.facebook.com/' . FacebookPageMessenger::API_VERSION . '/' . static::PAGE_ID . '/feed', $endpoint
        );

        // no "message": the post is the link's card alone
        parse_str($query, $arrParams);
        $this->assertEquals(['link' => static::URL, 'access_token' => static::TOKEN], $arrParams);
    }


    public function testAPhotoGoesToThePagePhotosWithItsText() : void
    {
        $image      = 'https://turbolab.it/immagini/reg/6/test-28906.png';
        // what would break the parameter, if it weren't encoded
        $text       = "Titolo: \"perché\" & #1?\nhttps://turbolab.it/5124\n\nL'abstract 100% <vero> 🎃";
        $messenger  = $this->buildMessenger(new MockResponse(json_encode(['id' => '300000000000003', 'post_id' => static::POST_ID])));

        // the post, not the photo: the address of the post is built on it
        $this->assertSame(static::POST_ID, $messenger->sendImage($image, $text));

        $this->assertCount(1, $this->arrRequests);
        $this->assertSame('POST', $this->arrRequests[0]['method']);

        [$endpoint, $query] = explode('?', $this->arrRequests[0]['url'], 2);
        $this->assertSame(
            'https://graph.facebook.com/' . FacebookPageMessenger::API_VERSION . '/' . static::PAGE_ID . '/photos', $endpoint
        );

        parse_str($query, $arrParams);
        $this->assertEquals(['url' => $image, 'caption' => $text, 'access_token' => static::TOKEN], $arrParams);
    }


    // ShareOnSocial sends this message to the Telegram errors channel
    public function testARefusalCarriesFacebooksOwnMessage() : void
    {
        $message    = 'Error validating access token: The session has been invalidated';
        $messenger  =
            $this->buildMessenger(new MockResponse(
                json_encode(['error' => ['message' => $message, 'type' => 'OAuthException', 'code' => 190]]),
                ['http_code' => 401]
            ));

        $this->expectException(FacebookException::class);
        $this->expectExceptionMessageIsOrContains($message);
        $messenger->sendUrl(static::URL);
    }


    // APP_FACEBOOK_ENABLED=false: skipped like Twitter and LinkedIn, where it raised an error, so an alert, at every share
    public function testADisabledMessengerSendsNothingAndRaisesNoError() : void
    {
        $messenger = $this->buildMessenger(new MockResponse(json_encode(['id' => static::POST_ID])), false);

        $this->assertSame('facebook-messenger-is-disable', $messenger->sendUrl(static::URL));
        $this->assertSame('facebook-messenger-is-disable', $messenger->sendMessage('test'));
        $this->assertSame('facebook-messenger-is-disable', $messenger->sendImage('https://turbolab.it/test.png', 'test'));
        $this->assertSame([], $this->arrRequests);
    }


    protected function buildMessenger(MockResponse $response, bool $enabled = true) : FacebookPageMessenger
    {
        $httpClient = new MockHttpClient(function(string $method, string $url) use($response) : MockResponse {

            $this->arrRequests[] = ['method' => $method, 'url' => $url];
            return $response;
        });

        return new FacebookPageMessenger(
            ['Facebook' => ['enabled' => $enabled, 'page' => ['id' => static::PAGE_ID, 'token' => static::TOKEN]]],
            $httpClient, new ParameterBag(['kernel.environment' => 'test']), $this->createStub(UrlGeneratorInterface::class)
        );
    }
}
