<?php
namespace App\Service;

use App\Exception\YouTubeException;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use stdClass;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TurboLabIt\BaseCommand\Service\ProjectDir;
use TurboLabIt\BaseCommand\Traits\EnvTrait;

use function Symfony\Component\Clock\now;


/**
 * Quota usage: https://console.cloud.google.com/apis/api/youtube.googleapis.com/quotas?invt=AbeCrw&project=turbolabit
 * Quota calculator: https://developers.google.com/youtube/v3/determine_quota_cost
 *
 * Default budget: 10.000 per day
 * playlistItems.list cost: 1, whatever maxResults (up to 50). Until 2026-11 the list came from search.list: 100 each,
 * so 100 calls a day at most
 */
class YouTubeChannelApi
{
    // a refresh is 1 unit (see above): this life comes from the searches, 100 units each. ShareOnSocial doesn't need a
    // short one: it records the videos it has shared
    const int CACHE_MINUTES     = 17;
    const string API_ENDPOINT   = "https://youtube.googleapis.com/youtube/v3/";
    // what playlistItems.list answers: a response the searches stored on disk (search.list, until 2026-11) is another kind
    const string RESPONSE_KIND  = 'youtube#playlistItemListResponse';

    use EnvTrait;


    public function __construct(
        #[\SensitiveParameter] #[Autowire(['apiKey' => '%env(APP_YOUTUBE_API_KEY)%', 'channelId' => '%env(APP_YOUTUBE_CHANNEL_ID)%'])]
        protected array $arrConfig, protected HttpClientInterface $httpClient,
        protected TagAwareCacheInterface $cache, protected ProjectDir $projectDir,
        protected ParameterBagInterface $parameters
    ) {}


    public function getLatestVideos(int $results = 10) : array
    {
        $cacheKey = "youtube_latest-videos_" . $this->arrConfig["channelId"]  ."_" . $results;

        if( $this->isNotProd() ) {

            $storedResponse = $this->getStoredResponse($cacheKey, 48);
            if( !empty($storedResponse) ) {
                return $storedResponse;
            }
        }

        return
            $this->cache->get($cacheKey, function (ItemInterface $cacheItem) use($results, $cacheKey) {

                $cacheLife = now()->format('H:i') < '06:00' ? (3600 * 3) : (static::CACHE_MINUTES * 60);

                try {
                    $response = $this->getLatestVideosUncached($results, $cacheKey);
                    $cacheItem->expiresAfter($cacheLife);

                } catch(YouTubeException $ex) {

                    $response = $this->getStoredResponse($cacheKey);

                    if( empty($response) ) {
                        throw $ex;
                    }

                    $cacheItem->expiresAfter(static::CACHE_MINUTES * 60 * 10);
                }

                return $response;
            });
    }


    /**
     * Every video of the channel is in its uploads playlist, whose ID is the channel's with UU in place of UC (the same
     * that channels.list gives in contentDetails.relatedPlaylists.uploads: checked on 2026-11-29). Shorts included, as
     * the search listed them
     */
    protected function getUploadsPlaylistId() : string
    {
        return 'UU' . substr($this->arrConfig["channelId"], 2);
    }


    protected function getLatestVideosUncached(int $results, string $storeFileName) : array
    {
        $apiEndpoint = static::API_ENDPOINT . "playlistItems";

        $arrParams = [
            // the parts cost nothing more: status for the privacy, contentDetails for the publication time
            "part"          => "snippet,contentDetails,status",
            "playlistId"    => $this->getUploadsPlaylistId(),
            "key"           => $this->arrConfig["apiKey"],
            "maxResults"    => $results
        ];

        $response =
            $this->httpClient->request('GET', $apiEndpoint, [
                'query'     => $arrParams,
                'timeout'   => 5
            ]);

        try {
            $txtJsonResponse= $response->getContent(false);
            $statusCode = $response->getStatusCode();
            if( $statusCode !== Response::HTTP_OK ) {
                throw new Exception($txtJsonResponse, $statusCode);
            }

            $this->storeResponse($txtJsonResponse, $storeFileName);

        } catch(Exception $ex) {
            throw new YouTubeException($ex->getCode(), $ex->getMessage(), $ex);
        }

        return $this->parseLatestVideosResponse($txtJsonResponse);
    }


    protected function parseLatestVideosResponse(string $txtJsonResponse) : array
    {
        $objResponse = json_decode($txtJsonResponse);

        // another kind (a response the searches stored on disk) has none of these fields: no videos, as no response
        if( !$objResponse instanceof stdClass || ($objResponse->kind ?? null) !== static::RESPONSE_KIND ) {
            return [];
        }

        $utcTimeZone    = new DateTimeZone('UTC');
        $currentTimeZone= new DateTimeZone(date_default_timezone_get());

        $arrVideos = [];
        foreach($objResponse->items as $oneVideoItem) {

            // public videos only, as the search listed them (with an API key the playlist has no others, today), and out:
            // a premiere still to come may have no publication time yet, and one such item would fail the whole list
            if(
                ($oneVideoItem->status->privacyStatus ?? null) !== 'public' ||
                !is_string($oneVideoItem->contentDetails->videoPublishedAt ?? null)
            ) {
                continue;
            }

            $videoId = $oneVideoItem->contentDetails->videoId;

            $arrVideos[] = (object)[
                "id"            => $videoId,
                "source"        => 'youtube',
                "url"           => "https://www.youtube.com/watch?v=" . $videoId,
                // no autoplay=1 here: the URL ends up in browser session history and would restart the video on back/restore
                "embedUrl"      => "https://www.youtube-nocookie.com/embed/" . $videoId . "?rel=0&enablejsapi=1",
                // raw, as the description: decoding it would turn an entity the title spells out into a character (the
                // search API returned it HTML-escaped, and it was decoded here)
                "title"         => $oneVideoItem->snippet->title,
                "abstract"      => trim($oneVideoItem->snippet->description),
                "thumbnails"    => $oneVideoItem->snippet->thumbnails,
                // when the video came out, as the search gave it: snippet.publishedAt is when it was added to the playlist
                "publishedAt"   =>
                    DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $oneVideoItem->contentDetails->videoPublishedAt, $utcTimeZone)
                        ->setTimezone($currentTimeZone)
            ];
        }

        // newest first, as the search (order=date) listed them: the playlist does too, this doesn't leave it to it
        usort($arrVideos, fn(stdClass $video1, stdClass $video2) => $video2->publishedAt <=> $video1->publishedAt);

        return $arrVideos;
    }


    protected function storeResponse(string $txtJsonResponse, string $storeFileName) : static
    {
        $fullFileName = $this->projectDir->getVarDirFromFilePath("$storeFileName.json");
        file_put_contents($fullFileName, $txtJsonResponse);
        return $this;
    }


    protected function getStoredResponse(string $storeFileName, ?int $maxHoursLife = null) : ?array
    {
        $fullFileName = $this->projectDir->getVarDirFromFilePath("$storeFileName.json");

        if( !is_readable($fullFileName) ) {
            return null;
        }

        if( !empty($maxHoursLife) ) {

            $fileTimeModification = filemtime($fullFileName);
            $ageInSeconds = time() - $fileTimeModification;

            // older than the hours given
            if ($ageInSeconds > $maxHoursLife * 3600) {
                return null;
            }
        }

        $txtJsonResponse = file_get_contents($fullFileName);

        if( empty($txtJsonResponse) ) {
            return null;
        }

        return $this->parseLatestVideosResponse($txtJsonResponse);
    }
}
