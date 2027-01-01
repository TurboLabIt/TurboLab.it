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
        // the legacy address, and the only one a term with a dot segment has (SearchDotSegmentListener)
        $queryStringTerm = trim( $this->request->query->getString('query') );

        if( !empty($queryStringTerm) && !static::hasDotSegment($queryStringTerm) ) {
            return $this->redirect( $this->generateSearchUrl($queryStringTerm), Response::HTTP_MOVED_PERMANENTLY);
        }

        $termToSearch = $queryStringTerm ?: $termToSearch;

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

            return $this->redirect( $this->generateSearchUrl( $this->getTermToSearch($termToSearch) ) );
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
            // only the editor's "Aggiungi un Download" window asks for the Downloads, here and in linkFileLatest()
            $this->loginRequired();

            $authorId   = $this->request->query->getBoolean('only-mine') && $this->getUser() ? $this->getUser()->getId() : null;
            $sort       = $this->request->query->get('sort') === 'date' ? 'date' : null;

            return
                $this->render('search/results-link-file.html.twig', [
                    'LocalResults' =>
                        $this->factory->createFileCollection()->loadSerp($this->getTermToSearch($termToSearch), $authorId, $sort)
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
            $this->loginRequired();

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
                    'LocalResults' =>
                        $this->factory->createArticleCollection()
                            ->loadSerp($this->getTermToSearch($termToSearch), $format, $authorId, $sort)
                ]);

        } catch(Exception $ex) {

            return $this->textErrorResponse($ex);
        }
    }


    /** from the query string when the path has none: SearchDotSegmentListener moves a term with a dot segment there */
    protected function getTermToSearch(string $termInPath) : string
    {
        return $termInPath === '' ? trim( $this->request->query->getString('query') ) : $termInPath;
    }


    /**
     * The term goes in as one encoded segment, as search.js puts it: through the router, its "/" would stay a separator.
     * One with a dot segment goes in the query string: in a path, the browser resolves the segment away, even as %2E,
     * and Symfony's router refuses it, both when it generates the address (since 8.1.12) and when it reads it (8.2.1)
     */
    protected function generateSearchUrl(string $termToSearch) : string
    {
        if( static::hasDotSegment($termToSearch) ) {
            return $this->generateUrl('app_search', ['query' => $termToSearch]);
        }

        $searchUrl = $this->generateUrl('app_search');
        return $termToSearch === '' ? $searchUrl : "$searchUrl/" . rawurlencode($termToSearch);
    }


    /** would the term leave a "." or a ".." between two slashes of the path (as Symfony's router looks for them)? */
    public static function hasDotSegment(string $termToSearch) : bool
    {
        return preg_match('#/\.\.?(?:/|$)#D', "/$termToSearch") === 1;
    }
}
