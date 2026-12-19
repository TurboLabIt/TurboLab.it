<?php
namespace App\Service;

use App\Exception\YouTubeException;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Psr\Log\LoggerInterface;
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
 * so 100 calls a day at most. videos.list cost: 1, for up to 50 videos
 */
class YouTubeChannelApi
{
    // a refresh is 1 unit (see above): this life comes from the searches, 100 units each. ShareOnSocial doesn't need a
    // short one: it records the videos it has shared
    const int CACHE_MINUTES     = 17;
    const string API_ENDPOINT   = "https://youtube.googleapis.com/youtube/v3/";
    // what playlistItems.list answers: a response the searches stored on disk (search.list, until 2026-11) is another kind
    const string RESPONSE_KIND  = 'youtube#playlistItemListResponse';
    // the channel's page, with YouTube's prompt to subscribe: the footer's links, the homepage's player, the newsletter
    const string CHANNEL_URL    = 'https://www.youtube.com/c/turbolabit?sub_confirmation=1';
    // a Short is square or vertical, and up to 3 minutes long: one, if uploaded before 2024-10-15 (YouTube's rule)
    const int SHORTS_MAX_SECONDS            = 180;
    const string SHORTS_MAX_SECONDS_SINCE   = '2024-10-15';
    const int SHORTS_MAX_SECONDS_BEFORE     = 60;
    // what isShort() reads of a videos.list: snippet for the date, contentDetails for the length, player for the aspect
    // ratio. A part costs nothing more
    const string SHORTS_PARTS   = 'snippet,contentDetails,player';
    // any width: the height that goes with it gives the aspect ratio
    const int SHORTS_MAX_WIDTH  = 1000;
    // the most that playlistItems.list and videos.list take at a time
    const int MAX_PER_REQUEST   = 50;
    // a stop for a list that never ended, far above the channel's: 6 pages in 2026-12
    const int MAX_PAGES         = 100;

    use EnvTrait;


    public function __construct(
        #[\SensitiveParameter] #[Autowire(['apiKey' => '%env(APP_YOUTUBE_API_KEY)%', 'channelId' => '%env(APP_YOUTUBE_CHANNEL_ID)%'])]
        protected array $arrConfig, protected HttpClientInterface $httpClient,
        protected TagAwareCacheInterface $cache, protected ProjectDir $projectDir,
        protected ParameterBagInterface $parameters,
        protected YouTubeOAuth $oAuth, protected LoggerInterface $logger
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
        $txtJsonResponse =
            $this->callApi("playlistItems", [
                // the parts cost nothing more: status for the privacy, contentDetails for the publication time
                "part"          => "snippet,contentDetails,status",
                "playlistId"    => $this->getUploadsPlaylistId(),
                "key"           => $this->arrConfig["apiKey"],
                "maxResults"    => $results
            ], $storeFileName);

        return $this->parseLatestVideosResponse($txtJsonResponse);
    }


    /**
     * Every video of the channel, newest first, for the calendar: the public ones and, when the owner of the channel has
     * authorized the site (YouTubeOAuth), the ones scheduled on YouTube. Each with its id, title, publishedAt, isShort and
     * url, which is null for a scheduled one: it is private until then, and its page opens for nobody else
     */
    public function getAllVideos() : array
    {
        return
            $this->cache->get($this->getAllVideosCacheKey(), function (ItemInterface $cacheItem) {

                $cacheItem->expiresAfter(static::CACHE_MINUTES * 60);
                return $this->getAllVideosUncached();
            });
    }


    public function forgetAllVideos() : static
    {
        $this->cache->delete( $this->getAllVideosCacheKey() );
        return $this;
    }


    protected function getAllVideosCacheKey() : string { return "youtube_all-videos_" . $this->arrConfig["channelId"]; }


    protected function getAllVideosUncached() : array
    {
        try {
            $accessToken = $this->oAuth->getAccessToken();

        } catch(YouTubeException $ex) {

            // the public videos don't need it
            $this->logger->error("The videos scheduled on YouTube can't be read: " . $ex->getMessage());
            $accessToken = null;
        }

        $arrParams = [
            "part"          => "snippet,contentDetails,status",
            "playlistId"    => $this->getUploadsPlaylistId(),
            "maxResults"    => static::MAX_PER_REQUEST
        ] + ( $accessToken === null ? ["key" => $this->arrConfig["apiKey"]] : [] );

        $arrVideos = $arrPrivateIds = [];

        for($page = 1; $page <= static::MAX_PAGES; $page++) {

            $txtJsonResponse = $this->callApi("playlistItems", $arrParams, null, $accessToken);

            // by ID: to the owner of the channel YouTube lists some videos twice (two out of 254, always the same, on
            // 2026-12-19), which it doesn't do with the API key
            foreach($this->parseLatestVideosResponse($txtJsonResponse) as $video) {
                $arrVideos[$video->id] = (object)[
                    'id' => $video->id, 'title' => $video->title, 'url' => $video->url, 'publishedAt' => $video->publishedAt,
                    'isShort' => false
                ];
            }

            $objResponse = json_decode($txtJsonResponse);

            foreach($objResponse->items ?? [] as $oneVideoItem) {

                if( ($oneVideoItem->status->privacyStatus ?? null) === 'private' ) {
                    $arrPrivateIds[$oneVideoItem->contentDetails->videoId] = $oneVideoItem->contentDetails->videoId;
                }
            }

            if( empty($objResponse->nextPageToken) ) {
                break;
            }

            $arrParams["pageToken"] = $objResponse->nextPageToken;
        }

        try {
            foreach($this->getShortIdsUncached( array_keys($arrVideos) ) as $shortId) {
                $arrVideos[$shortId]->isShort = true;
            }

        } catch(YouTubeException $ex) {

            // they stay in the list, as videos like the others
            $this->logger->error("The Shorts can't be told from the other YouTube videos: " . $ex->getMessage());
        }

        if( $accessToken !== null ) {
            $arrVideos = array_merge($arrVideos, $this->getScheduledVideos($arrPrivateIds, $accessToken));
        }

        usort($arrVideos, fn(stdClass $video1, stdClass $video2) => $video2->publishedAt <=> $video1->publishedAt);

        return $arrVideos;
    }


    /**
     * The ones of these private videos that have a date to come out. The others are private to stay so: nothing of them
     * leaves this method
     */
    protected function getScheduledVideos(array $arrVideoIds, #[\SensitiveParameter] string $accessToken) : array
    {
        $currentTimeZone = new DateTimeZone(date_default_timezone_get());

        $arrVideos = [];
        foreach(array_chunk($arrVideoIds, static::MAX_PER_REQUEST) as $arrSomeVideoIds) {

            $txtJsonResponse =
                $this->callApi("videos", [
                    "part"      => "status," . static::SHORTS_PARTS,
                    "id"        => implode(',', $arrSomeVideoIds),
                    "maxWidth"  => static::SHORTS_MAX_WIDTH
                ], null, $accessToken);

            foreach(json_decode($txtJsonResponse)->items ?? [] as $oneVideo) {

                $publishAt = $oneVideo->status->publishAt ?? null;

                if( ($oneVideo->status->privacyStatus ?? null) !== 'private' || !is_string($publishAt) ) {
                    continue;
                }

                $arrVideos[] = (object)[
                    'id'            => $oneVideo->id,
                    'title'         => $oneVideo->snippet->title,
                    'url'           => null,
                    'publishedAt'   => new DateTimeImmutable($publishAt)->setTimezone($currentTimeZone),
                    'isShort'       => $this->isShort($oneVideo)
                ];
            }
        }

        return $arrVideos;
    }


    /** Where who runs the channel edits a video, out or scheduled */
    public function getStudioUrl(string $videoId) : string { return "https://studio.youtube.com/video/$videoId/edit"; }


    /**
     * Which of these videos are Shorts: the uploads playlist lists them with the others, and doesn't say. videos.list gives
     * what tells them apart: the length, and the aspect ratio as the size of the player for a given width (embedWidth and
     * embedHeight, only when the request asks for a maxWidth or a maxHeight). Cached as the list is: anyone can open the
     * newsletter's preview, which asks this at every visit
     */
    public function getShortIds(array $arrVideoIds) : array
    {
        if( empty($arrVideoIds) ) {
            return [];
        }

        sort($arrVideoIds);
        $cacheKey = "youtube_short-ids_" . md5( implode(',', $arrVideoIds) );

        return
            $this->cache->get($cacheKey, function (ItemInterface $cacheItem) use($arrVideoIds) {

                $cacheItem->expiresAfter(static::CACHE_MINUTES * 60);
                return $this->getShortIdsUncached($arrVideoIds);
            });
    }


    protected function getShortIdsUncached(array $arrVideoIds) : array
    {
        $arrShortIds = [];
        foreach(array_chunk($arrVideoIds, static::MAX_PER_REQUEST) as $arrSomeVideoIds) {

            $txtJsonResponse =
                $this->callApi("videos", [
                    "part"      => static::SHORTS_PARTS,
                    "id"        => implode(',', $arrSomeVideoIds),
                    "key"       => $this->arrConfig["apiKey"],
                    "maxWidth"  => static::SHORTS_MAX_WIDTH
                ]);

            foreach(json_decode($txtJsonResponse)->items ?? [] as $oneVideo) {

                if( $this->isShort($oneVideo) ) {
                    $arrShortIds[] = $oneVideo->id;
                }
            }
        }

        return $arrShortIds;
    }


    /** For an item of videos.list asked with SHORTS_PARTS and SHORTS_MAX_WIDTH */
    protected function isShort(stdClass $oneVideo) : bool
    {
        // an ISO 8601 duration: PT9S, PT4M18S, P0D for a live stream still to come
        try {
            $duration       = new DateInterval($oneVideo->contentDetails->duration ?? '');
            $lengthSeconds  = new DateTimeImmutable('@0')->add($duration)->getTimestamp();

        } catch(Exception) {
            return false;
        }

        // 2025-05-03T07:30:18Z: as text, it sorts as the date does
        $publishedAt    = $oneVideo->snippet->publishedAt ?? static::SHORTS_MAX_SECONDS_SINCE;
        $maxSeconds     =
            $publishedAt < static::SHORTS_MAX_SECONDS_SINCE ? static::SHORTS_MAX_SECONDS_BEFORE : static::SHORTS_MAX_SECONDS;

        // no size when YouTube doesn't know the aspect ratio (yet): a video like the others
        $width  = (int)($oneVideo->player->embedWidth ?? 0);
        $height = (int)($oneVideo->player->embedHeight ?? 0);

        return $width > 0 && $height >= $width && $lengthSeconds <= $maxSeconds;
    }


    /**
     * The API's answer to a GET of one of its methods, stored on disk as it came when a name is given (for when YouTube
     * fails), or a YouTubeException with YouTube's own status. The caller gives our API key ("key") or, to read as the
     * owner of the channel, the access token: never both, since YouTube refuses the two from different Google projects
     */
    protected function callApi(
        string $apiMethod, array $arrParams, ?string $storeFileName = null, #[\SensitiveParameter] ?string $accessToken = null
    ) : string
    {
        $response =
            $this->httpClient->request('GET', static::API_ENDPOINT . $apiMethod, [
                'query'         => $arrParams,
                'auth_bearer'   => $accessToken,
                'timeout'       => 5
            ]);

        try {
            $txtJsonResponse= $response->getContent(false);
            $statusCode = $response->getStatusCode();
            if( $statusCode !== Response::HTTP_OK ) {
                throw new Exception($txtJsonResponse, $statusCode);
            }

            if( $storeFileName !== null ) {
                $this->storeResponse($txtJsonResponse, $storeFileName);
            }

        } catch(Exception $ex) {
            throw new YouTubeException($ex->getCode(), $ex->getMessage(), $ex);
        }

        return $txtJsonResponse;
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

            $videoId    = $oneVideoItem->contentDetails->videoId;
            $description= trim($oneVideoItem->snippet->description);
            $thumbnails = $oneVideoItem->snippet->thumbnails;

            $arrVideos[] = (object)[
                "id"            => $videoId,
                "source"        => 'youtube',
                "url"           => "https://www.youtube.com/watch?v=" . $videoId,
                // no autoplay=1 here: the URL ends up in browser session history and would restart the video on back/restore
                "embedUrl"      => "https://www.youtube-nocookie.com/embed/" . $videoId . "?rel=0&enablejsapi=1",
                // raw, as the description: decoding it would turn an entity the title spells out into a character (the
                // search API returned it HTML-escaped, and it was decoded here)
                "title"         => $oneVideoItem->snippet->title,
                "abstract"      => $description,
                // up to the first blank line: the newsletter shows it under the thumbnail
                "firstParagraph"=> trim( preg_replace('/\R\s*\R.*/su', '', $description) ?? $description ),
                "thumbnails"    => $thumbnails,
                // the biggest without black bands, for a picture at full width: maxres is 1280x720 (a video may have none),
                // high, which every video has, is 480x360 with a band above and one below
                "largeThumbnailUrl" => ($thumbnails->maxres ?? $thumbnails->high ?? null)?->url,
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
