<?php
namespace App\Tests\ZZ_Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TurboLabIt\MessengersBundle\TelegramMessenger;


/**
 * What ShareOnSocial sends to Telegram, and the link it prints: the package's own methods, with Telegram replaced by a
 * MockHttpClient, so nothing is posted. The escaping of the message is ShareOnSocialTelegramEscapeTest's
 */
class ShareOnTelegramTest extends TestCase
{
    const string TOKEN      = 'fake';
    const int MESSAGE_ID    = 4321;
    const string MESSAGE    = '<b>📰 <a href="https://turbolab.it/1939">Un titolo</a></b>';
    const array BUTTON      = ['text' => '👉🏻 LEGGI TUTTO 👈🏻', 'url' => 'https://turbolab.it/1939'];

    protected array $arrRequests = [];


    public function testTheMessageGoesToTheChannelAndItsLinkComesBack() : void
    {
        $messenger  = $this->buildMessenger();
        $reply      = $messenger->setMessageButtons([static::BUTTON])->sendMessageToChannel(static::MESSAGE);

        $this->assertSame('https://t.me/test_channel/' . static::MESSAGE_ID, $messenger->buildNewMessageUrl($reply));

        $this->assertCount(1, $this->arrRequests);
        $this->assertSame('POST', $this->arrRequests[0]['method']);

        [$endpoint, $query] = explode('?', $this->arrRequests[0]['url'], 2);
        $this->assertSame('https://api.telegram.org/bot' . static::TOKEN . '/sendMessage', $endpoint);

        parse_str($query, $arrParams);
        $this->assertEquals([
            'chat_id'                   => '@test_channel',
            'text'                      => '[TEST] ' . static::MESSAGE,
            'parse_mode'                => 'HTML',
            'disable_web_page_preview'  => '0',
            'disable_notification'      => '0',
            'reply_markup'              => json_encode(['inline_keyboard' => [[static::BUTTON]]])
        ], $arrParams);
    }


    // APP_TELEGRAM_ENABLED=false: skipped like the other services, with a link that says why. The messenger's own answer had
    // no message ID in it: two PHP warnings at every share, and a link to the channel
    public function testADisabledMessengerSendsNothingAndSaysSoInTheLink() : void
    {
        $messenger  = $this->buildMessenger(false);
        $reply      = $messenger->sendMessageToChannel(static::MESSAGE);

        $this->assertFalse($reply->enabled);
        $this->assertSame('https://t.me/test_channel/telegram-messenger-is-disable', $messenger->buildNewMessageUrl($reply));
        $this->assertSame([], $this->arrRequests);
    }


    protected function buildMessenger(bool $enabled = true) : TelegramMessenger
    {
        $httpClient = new MockHttpClient(function(string $method, string $url) : MockResponse {

            $this->arrRequests[] = ['method' => $method, 'url' => $url];
            return new MockResponse(json_encode(['ok' => true, 'result' => ['message_id' => static::MESSAGE_ID]]));
        });

        return new TelegramMessenger(
            ['Telegram' => ['enabled' => $enabled, 'token' => static::TOKEN, 'channelId' => '@test_channel']],
            $httpClient, new ParameterBag(['kernel.environment' => 'test']), $this->createStub(UrlGeneratorInterface::class)
        );
    }
}
