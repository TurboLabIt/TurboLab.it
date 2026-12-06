<?php
namespace App\Service;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;


/**
 * IndexNow (https://www.indexnow.org): tells the search engines that take part (Bing, Yandex, Seznam, Naver, Yep,
 * Amazon; not Google) that an address of the site is new or changed, instead of waiting for their crawler to come back.
 * The key that proves the site is ours comes from the app's secret, so each environment has its own and none is in the
 * repository; the site serves it at /{key}.txt (IndexNowController), where the engines check it.
 *
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md
 */
class IndexNow
{
    // the name ShareOnSocial's --service takes
    const string SERVICE_NAME           = 'indexnow';
    // any endpoint shares a submission with every engine that takes part
    const string ENDPOINT               = 'https://api.indexnow.org/indexnow';
    const int MAX_URLS_PER_REQUEST      = 10000;
    const int TIMEOUT_SECONDS           = 15;


    public function __construct(
        protected HttpClientInterface $httpClient, protected UrlGeneratorInterface $urlGenerator,
        #[Autowire(param: 'kernel.secret')] #[\SensitiveParameter] protected string $secret
    ) {}


    public function getKey() : string { return hash_hmac('sha256', 'indexnow', $this->secret); }


    public function getKeyUrl() : string
    {
        return $this->urlGenerator->generate('app_indexnow_key', ['key' => $this->getKey()], UrlGeneratorInterface::ABSOLUTE_URL);
    }


    /**
     * One request for up to MAX_URLS_PER_REQUEST addresses of the site. Returns the status: 200 received, 202 received
     * with the key still to be checked (the first time). Anything else throws, with what the endpoint said
     */
    public function submit(array $arrUrls) : int
    {
        $arrUrls = array_values( array_unique($arrUrls) );
        $keyUrl  = $this->getKeyUrl();
        $host    = (string)parse_url($keyUrl, PHP_URL_HOST);

        if( empty($arrUrls) || count($arrUrls) > static::MAX_URLS_PER_REQUEST ) {
            throw new InvalidArgumentException("IndexNow takes from 1 to " . static::MAX_URLS_PER_REQUEST . " addresses at a time, not " . count($arrUrls));
        }

        // the engines refuse the whole request (422) for a single address of another host
        foreach($arrUrls as $url) {

            if( parse_url($url, PHP_URL_HOST) !== $host ) {
                throw new InvalidArgumentException("##$url## isn't an address of ##$host##, the host of the IndexNow key");
            }
        }

        $response =
            $this->httpClient->request('POST', static::ENDPOINT, [
                'json'      => [
                    'host'          => $host,
                    'key'           => $this->getKey(),
                    'keyLocation'   => $keyUrl,
                    'urlList'       => $arrUrls
                ],
                'timeout'   => static::TIMEOUT_SECONDS
            ]);

        $status = $response->getStatusCode();
        if( !in_array($status, [200, 202], true) ) {
            throw new RuntimeException("IndexNow answered $status: " . mb_substr(trim($response->getContent(false)), 0, 300));
        }

        return $status;
    }
}
