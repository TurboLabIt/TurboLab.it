<?php
namespace App\Service;

use App\Exception\YouTubeException;
use Exception;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TurboLabIt\BaseCommand\Service\ProjectDir;

use function Symfony\Component\Clock\now;


/**
 * The owner of the YouTube channel lets the site read it as they see it: the only way to get the videos scheduled on
 * YouTube, which are private until they come out. An API key sees the public ones only, and YouTube has no service
 * accounts. An administrator authorizes it once, from /setup/youtube/auth/ (YouTubeAuthController); the refresh token
 * Google gives stays in var/, and each reading of the channel gets an access token (1 hour) with it.
 *
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md
 * 📚 https://developers.google.com/identity/protocols/oauth2/web-server
 */
class YouTubeOAuth
{
    const string AUTH_URL       = 'https://accounts.google.com/o/oauth2/v2/auth';
    const string TOKEN_URL      = 'https://oauth2.googleapis.com/token';
    // it reads the account's YouTube data and changes nothing
    const string SCOPE          = 'https://www.googleapis.com/auth/youtube.readonly';
    const string TOKEN_FILE     = 'youtube/oauth-token.json';
    const int TIMEOUT_SECONDS   = 10;


    public function __construct(
        #[\SensitiveParameter] #[Autowire([
            'clientId'      => '%env(APP_YOUTUBE_OAUTH_CLIENT_ID)%',
            'clientSecret'  => '%env(APP_YOUTUBE_OAUTH_CLIENT_SECRET)%',
            'channelId'     => '%env(APP_YOUTUBE_CHANNEL_ID)%'
        ])]
        protected array $arrConfig, protected HttpClientInterface $httpClient, protected ProjectDir $projectDir
    ) {}


    public function isConfigured() : bool
    {
        return !empty($this->arrConfig['clientId']) && !empty($this->arrConfig['clientSecret']);
    }


    public function isAuthorized() : bool { return $this->isConfigured() && $this->getRefreshToken() !== null; }


    /** Google's page where the owner of the channel says yes, then sent back to $returnToUrl with a code */
    public function getAuthUrl(string $returnToUrl, string $state) : string
    {
        return static::AUTH_URL . '?' . http_build_query([
            'client_id'     => $this->arrConfig['clientId'],
            'redirect_uri'  => $returnToUrl,
            'response_type' => 'code',
            'scope'         => static::SCOPE,
            'state'         => $state,
            // Google gives a refresh token only for these two, and the second time only if it asks for the consent again
            'access_type'   => 'offline',
            'prompt'        => 'consent'
        ]);
    }


    /** Trades the code Google came back with for the refresh token, and stores it if it is our channel's */
    public function authorize(#[\SensitiveParameter] string $code, string $returnToUrl) : static
    {
        $arrToken =
            $this->requestToken([
                'grant_type'    => 'authorization_code',
                'code'          => $code,
                'redirect_uri'  => $returnToUrl
            ]);

        if( empty($arrToken['refresh_token']) ) {
            throw new YouTubeException(Response::HTTP_BAD_GATEWAY, "Google non ha dato il refresh token. Prova di nuovo");
        }

        $this
            ->enforceOurChannel($arrToken['access_token'])
            ->storeRefreshToken($arrToken['refresh_token']);

        return $this;
    }


    /** An access token to read the channel as its owner, or null when nobody has authorized the site */
    public function getAccessToken() : ?string
    {
        if( !$this->isAuthorized() ) {
            return null;
        }

        return
            $this->requestToken([
                'grant_type'    => 'refresh_token',
                'refresh_token' => $this->getRefreshToken()
            ])['access_token'];
    }


    protected function requestToken(#[\SensitiveParameter] array $arrParams) : array
    {
        try {
            $response =
                $this->httpClient->request('POST', static::TOKEN_URL, [
                    'body'      => $arrParams + [
                        'client_id'     => $this->arrConfig['clientId'],
                        'client_secret' => $this->arrConfig['clientSecret']
                    ],
                    'timeout'   => static::TIMEOUT_SECONDS
                ]);

            $statusCode = $response->getStatusCode();
            $content    = $response->getContent(false);

        } catch(Exception $ex) {
            throw new YouTubeException(Response::HTTP_BAD_GATEWAY, "Google OAuth: " . $ex->getMessage(), $ex);
        }

        $arrToken = json_decode($content, true);

        if( $statusCode === Response::HTTP_OK && !empty($arrToken['access_token']) ) {
            return $arrToken;
        }

        // revoked or expired, for good: without it the calendar asks the administrators for a new one
        if( $arrParams['grant_type'] === 'refresh_token' && ($arrToken['error'] ?? null) === 'invalid_grant' ) {
            $this->forgetRefreshToken();
        }

        // Google's reason only: a successful answer, whatever is missing from it, carries a token
        $reason = trim( ($arrToken['error'] ?? '') . ' ' . ($arrToken['error_description'] ?? '') );
        throw new YouTubeException(Response::HTTP_BAD_GATEWAY, "Google OAuth: HTTP $statusCode $reason");
    }


    /**
     * A Google account can have more than one channel, and whoever authorizes picks one: another channel's token would
     * list that one's videos, the private ones included
     */
    protected function enforceOurChannel(#[\SensitiveParameter] string $accessToken) : static
    {
        try {
            $response =
                $this->httpClient->request('GET', YouTubeChannelApi::API_ENDPOINT . 'channels', [
                    'query'         => ['part' => 'id', 'mine' => 'true'],
                    'auth_bearer'   => $accessToken,
                    'timeout'       => static::TIMEOUT_SECONDS
                ]);

            $statusCode = $response->getStatusCode();
            $content    = $response->getContent(false);

        } catch(Exception $ex) {
            throw new YouTubeException(Response::HTTP_BAD_GATEWAY, "YouTube: " . $ex->getMessage(), $ex);
        }

        // such as the YouTube Data API not enabled in the project of the OAuth client: YouTube says it
        if( $statusCode !== Response::HTTP_OK ) {
            throw new YouTubeException(Response::HTTP_BAD_GATEWAY, "YouTube: HTTP $statusCode $content");
        }

        $arrChannelIds = array_column(json_decode($content, true)['items'] ?? [], 'id');

        if( !in_array($this->arrConfig['channelId'], $arrChannelIds, true) ) {

            throw new YouTubeException(
                Response::HTTP_FORBIDDEN,
                "Non è il canale di TurboLab.it, ma: " . ( implode(', ', $arrChannelIds) ?: 'nessun canale' ) .
                ". Riprova scegliendo il canale " . $this->arrConfig['channelId']
            );
        }

        return $this;
    }


    protected function getRefreshToken() : ?string
    {
        $filePath = $this->projectDir->getVarDirFromFilePath(static::TOKEN_FILE);

        if( !is_readable($filePath) ) {
            return null;
        }

        $refreshToken = json_decode((string)file_get_contents($filePath), true)['refresh_token'] ?? null;
        return is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null;
    }


    protected function storeRefreshToken(#[\SensitiveParameter] string $refreshToken) : static
    {
        $filePath   = $this->projectDir->getVarDirFromFilePath(static::TOKEN_FILE);
        $dirPath    = dirname($filePath);
        $json       = json_encode(['refresh_token' => $refreshToken, 'authorized_at' => now()->format(DATE_ATOM)], JSON_PRETTY_PRINT);

        // for the web server's user only: var/ is readable by everyone on the server. cache-clear.sh, which resets the
        // permissions of var/ at every deploy, locks this folder again
        if( !is_dir($dirPath) ) {
            @mkdir($dirPath, 0700, true);
        }

        // tempnam() creates the file 0600, before the token is in it; outside a folder it can write to, it falls back to /tmp
        $tempFilePath = is_writable($dirPath) ? @tempnam($dirPath, 'token') : false;

        if( $tempFilePath === false || @file_put_contents($tempFilePath, $json) === false || !@rename($tempFilePath, $filePath) ) {

            if( $tempFilePath !== false ) {
                @unlink($tempFilePath);
            }

            throw new YouTubeException(Response::HTTP_INTERNAL_SERVER_ERROR, "Impossibile scrivere $filePath");
        }

        return $this;
    }


    protected function forgetRefreshToken() : static
    {
        @unlink( $this->projectDir->getVarDirFromFilePath(static::TOKEN_FILE) );
        return $this;
    }
}
