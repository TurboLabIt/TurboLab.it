<?php
namespace App\EventListener;

use App\Controller\SearchController;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;


/**
 * The search term travels in the path, where Symfony's router refuses a "." or ".." segment (a 404), even with its
 * slash encoded: "./configure" and "cd ../.." couldn't be searched. Such a term moves to the query string, whoever put
 * it in the path: search.js, the forum, the editor's link pickers, the browser's search box (open-search.xml), an old
 * link. It must run before the router (RouterListener, priority 32)
 */
class SearchDotSegmentListener
{
    // the search page or one of its endpoints, then the term
    const string PATH_REGEX = '#^(/' . SearchController::SECTION_SLUG . '(?:/ajax/[a-z-]+)?)/(.*)$#s';


    #[AsEventListener(event: KernelEvents::REQUEST, priority: 33)]
    public function onKernelRequest(RequestEvent $event) : void
    {
        $request = $event->getRequest();

        if(
            !$event->isMainRequest() ||
            !preg_match(static::PATH_REGEX, rawurldecode($request->getPathInfo()), $arrMatch) ||
            !SearchController::hasDotSegment($arrMatch[2])
        ) {
            return;
        }

        $arrQueryString = ['query' => $arrMatch[2]] + $request->query->all();

        $event->setResponse(
            new RedirectResponse(
                $request->getBaseUrl() . $arrMatch[1] . '?' . http_build_query($arrQueryString, '', '&', PHP_QUERY_RFC3986)
            )
        );
    }
}
