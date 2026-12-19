<?php
namespace App\Controller;

use App\Service\HtmlProcessorBase;
use App\Service\Sentinel\ArticleSentinel;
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
    public function calendar(ArticleSentinel $sentinel) : Response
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
                'color' => $article->isNews() ? 'green' : 'blue'
            ];
        }

        return $this->json($arrResponseData);
    }
}
