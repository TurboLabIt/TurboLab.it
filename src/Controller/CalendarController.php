<?php
namespace App\Controller;

use App\Exception\YouTubeException;
use App\Service\HtmlProcessorBase;
use App\Service\Sentinel\ArticleSentinel;
use App\Service\YouTubeChannelApi;
use App\Service\YouTubeOAuth;
use DateTimeImmutable;
use Error;
use Exception;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Clock\now;


class CalendarController extends BaseController
{
    #[Route('/calendario', name: 'app_calendar')]
    public function calendar(ArticleSentinel $sentinel, YouTubeOAuth $youTubeOAuth) : Response
    {
        $now = now();

        $articles = $this->factory->createArticleCollection()->loadFirstAndLastPublished();

        $firstArticle       = $articles->popFirst();
        $minCalendarDate    = $firstArticle?->getPublishedAt() ?? $now;

        $lastArticle        = $articles->popFirst();
        $maxCalendarDate    = $lastArticle?->getPublishedAt() ?? $now;

        return
            $this->render('calendar/index.html.twig', [
                'metaTitle'                 => 'Calendario pubblicazioni',
                'activeMenu'                => null,
                'FrontendHelper'            => $this->frontendHelper,
                'minCalendarDate'           => $minCalendarDate->modify('-1 day')->format('Y-m-d'),
                'maxCalendarDate'           => $maxCalendarDate->modify('+1 day')->format('Y-m-d'),
                'calendarEventsLoadingUrl'  => $this->generateUrl('app_calendar_events'),
                'calendarVideosLoadingUrl'  => $this->generateUrl('app_calendar_videos'),
                // the administrators are asked for the authorization YouTube's scheduled videos need, the first time and
                // when Google stops taking the one they gave
                'youTubeAuthUrl'            =>
                    ( $this->getCurrentUser()?->isAdmin() ?? false ) && $youTubeOAuth->isConfigured() && !$youTubeOAuth->isAuthorized()
                        ? $this->generateUrl('app_youtube_auth') : null,
                'canMoveArticles'           => $sentinel->canMoveOnCalendar(),
                'hasAds'                    => $this->hasAdsForCurrentUser()
            ]);
    }


    #[Route('/calendario/eventi', name: 'app_calendar_events')]
    public function calendarEvents() : JsonResponse
    {
        $txtStartDate   = $this->request->query->get('start');
        $txtEndDate     = $this->request->query->get('end');

        try {
            if( empty($txtStartDate) || empty($txtEndDate) ) {
                throw new BadRequestException();
            }

            $startDate  = new DateTimeImmutable($txtStartDate)->setTime(0, 0);
            $endDate    = new DateTimeImmutable($txtEndDate)->setTime(23, 59);

            $articles   = $this->factory->createArticleCollection()->loadByPublishedDateInterval($startDate, $endDate);

        } catch (Exception|Error) {

            return $this->json([], Response::HTTP_BAD_REQUEST);
        }

        $arrResponseData = [];

        foreach($articles as $article) {

            $arrResponseData[] = [
                // calendar.js puts it in the address that moves the article. The events are the same for everyone, since
                // this route skips the login (AUTH_IGNORED_ROUTES): who may move them comes with the page
                'id'    => $article->getId(),
                // html_entity_decode is DANGEROUS! But here it's safe+needed, bc $this->json() re-encodes
                'title' => HtmlProcessorBase::decode( $article->getTitle() ),
                'url'   => $article->getUrl(),
                'start' => $article->getPublishedAt()->format('Y-m-d H:i'),
                // its icon: calendar.css
                'className' => $article->isNews() ? 'tli-calendar-news' : 'tli-calendar-article'
            ];
        }

        return $this->json($arrResponseData);
    }


    /**
     * Every video of the YouTube channel, newest first, the scheduled ones included: a few hundred, asked for once for
     * the whole calendar. Apart from the articles, which then neither wait for YouTube nor fail with it.
     *
     * An administrator's click opens a video in YouTube Studio, the scheduled ones too. Nobody else gets the ID of a
     * scheduled video, which is still private: this route reads the user, unlike the articles' one
     */
    #[Route('/calendario/video', name: 'app_calendar_videos')]
    public function calendarVideos(YouTubeChannelApi $youTube) : JsonResponse
    {
        try {
            $arrVideos = $youTube->getAllVideos();

        } catch(YouTubeException) {
            return $this->json([], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $isAdmin            = $this->getCurrentUser()?->isAdmin() ?? false;
        $arrResponseData    = [];

        foreach($arrVideos as $video) {

            $url = $isAdmin ? $youTube->getStudioUrl($video->id) : $video->url;

            $arrResponseData[] = [
                'title'     => $video->title,
                'start'     => $video->publishedAt->format('Y-m-d H:i'),
                // its icon: calendar.css
                'className' => $video->isShort ? 'tli-calendar-short' : 'tli-calendar-video'
            // a scheduled video has no address yet, and FullCalendar would link a null one to /null
            ] + ( $url === null ? [] : ['url' => $url] );
        }

        return $this->json($arrResponseData);
    }
}
