<?php
namespace App\Controller;

use App\Exception\AjaxOnlyException;
use Exception;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;


/**
 * 📚 https://support.google.com/programmable-search/answer/4513751
 */
class SearchController extends BaseController
{
    const int CACHE_DEFAULT_EXPIRY  = 60 * 90; // 90 minutes
    const string SECTION_SLUG       = "cerca";


    #[Route('/' . self::SECTION_SLUG . '/{termToSearch}', requirements: ['termToSearch' => '.*'], name: 'app_search')]
    public function search(string $termToSearch = '') : Response
    {
        // legacy redirect
        $legacyQueryStringParam = trim( $this->request->query->getString('query') );

        if( !empty($legacyQueryStringParam) ){
            return $this->redirect( $this->generateSearchUrl($legacyQueryStringParam), Response::HTTP_MOVED_PERMANENTLY);
        }

        return
            $this->render('search/serp.html.twig', [
                'metaTitle'         => empty($termToSearch) ? "Cerca su TurboLab.it" : "Risultati della ricerca per: $termToSearch",
                'metaRobots'        => 'noindex,follow',
                'activeMenu'        => static::SECTION_SLUG,
                'FrontendHelper'    => $this->frontendHelper,
                'termToSearch'      => $termToSearch,
                'hasAds'            => $this->hasAdsForCurrentUser()
            ]);
    }


    #[Route('/' . self::SECTION_SLUG . '/ajax/serp/{termToSearch}', requirements: ['termToSearch' => '.*'], name: 'app_search_ajax', priority: 1)]
    public function performSearch(string $termToSearch = '') : Response
    {
        try {
            $this->ajaxOnly();

        } catch(AjaxOnlyException){

            return $this->redirect( $this->generateSearchUrl($termToSearch) );
        }

        return $this->searchResultResponse('search/results.html.twig', $termToSearch);
    }


    #[Route('/' . self::SECTION_SLUG . '/ajax/forum/{termToSearch}', requirements: ['termToSearch' => '.*'], name: 'app_search_ajax_forum', priority: 1)]
    public function performSearchForForum(string $termToSearch = '') : Response
    {
        return $this->searchResultResponse('search/results-forum.html.twig', $termToSearch);
    }


    #[Route('/' . self::SECTION_SLUG . '/ajax/link-article/{termToSearch}', requirements: ['termToSearch' => '.*'], name: 'app_search_ajax_link-article', priority: 1)]
    public function performSearchForLinkArticle(string $termToSearch = '') : Response
    {
        return $this->searchResultResponse('search/results-link-article.html.twig', $termToSearch);
    }


    #[Route('/' . self::SECTION_SLUG . '/ajax/link-file/{termToSearch}', requirements: ['termToSearch' => '.*'], name: 'app_search_ajax_link-file', priority: 1)]
    public function performSearchForLinkFile(string $termToSearch = '') : Response
    {
        $this->ajaxOnly();

        try {

            $authorId   = $this->request->query->getBoolean('only-mine') && $this->getUser() ? $this->getUser()->getId() : null;
            $sort       = $this->request->query->get('sort') === 'date' ? 'date' : null;

            return
                $this->render('search/results-link-file.html.twig', [
                    'LocalResults' => $this->factory->createFileCollection()->loadSerp($termToSearch, $authorId, $sort)
                ]);

        } catch(Exception $ex) {

            return $this->textErrorResponse($ex);
        }
    }


    #[Route('/' . self::SECTION_SLUG . '/ajax/link-article-latest', name: 'app_search_ajax_link-article-latest', priority: 1)]
    public function linkArticleLatest() : Response
    {
        $this->ajaxOnly();

        try {

            $format     = $this->request->query->getInt('format') ?: null;
            $authorId   = $this->request->query->getBoolean('only-mine') && $this->getUser() ? $this->getUser()->getId() : null;

            return
                $this->render('search/results-link-article.html.twig', [
                    'LocalResults' => $this->factory->createArticleCollection()->loadLatestForLinkPicker($format, $authorId)
                ]);

        } catch(Exception $ex) {

            return $this->textErrorResponse($ex);
        }
    }


    #[Route('/' . self::SECTION_SLUG . '/ajax/link-file-latest', name: 'app_search_ajax_link-file-latest', priority: 1)]
    public function linkFileLatest() : Response
    {
        $this->ajaxOnly();

        try {

            $authorId = $this->request->query->getBoolean('only-mine') && $this->getUser() ? $this->getUser()->getId() : null;

            return
                $this->render('search/results-link-file.html.twig', [
                    'LocalResults' => $this->factory->createFileCollection()->loadLatest($authorId)
                ]);

        } catch(Exception $ex) {

            return $this->textErrorResponse($ex);
        }
    }


    protected function searchResultResponse(string $twigTemplatePath, string $termToSearch = '') : Response
    {
        $this->ajaxOnly();

        try {

            $format     = $this->request->query->getInt('format') ?: null;
            $authorId   = $this->request->query->getBoolean('only-mine') && $this->getUser() ? $this->getUser()->getId() : null;
            $sort       = $this->request->query->get('sort') === 'date' ? 'date' : null;

            return
                $this->render($twigTemplatePath, [
                    'LocalResults' => $this->factory->createArticleCollection()->loadSerp($termToSearch, $format, $authorId, $sort)
                ]);

        } catch(Exception $ex) {

            return $this->textErrorResponse($ex);
        }
    }


    /**
     * The term goes in as one encoded segment, as search.js puts it. Through the router, a "/" in the term stays a
     * separator, so the "." or ".." of "./configure" or "cd ../.." became a path segment that the browser resolves
     * away, even as %2E (the search lost its term, or led to the homepage), and that Symfony's router refuses to
     * generate since 8.1.12: an exception, or in production an empty URL and a 500
     */
    protected function generateSearchUrl(string $termToSearch) : string
    {
        $searchUrl  = $this->generateUrl('app_search');
        $segment    = rawurlencode($termToSearch);

        // a term made of one or two dots can't travel in the path at all
        return in_array($segment, ['', '.', '..'], true) ? $searchUrl : "$searchUrl/$segment";
    }
}
