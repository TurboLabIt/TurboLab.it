<?php
namespace App\Controller;

use App\Service\Cms\Article;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use TurboLabIt\PaginatorBundle\Exception\PaginatorOverflowException;
use App\Service\User;


class AuthorContoller extends BaseController
{
    const int CACHE_DEFAULT_EXPIRY = 60 * 240; // 4 hours
    const string SECTION_SLUG = "utenti";

    protected User $mainAuthor;


    #[Route('/' . self::SECTION_SLUG . '/{usernameClean}/{page<0|1>}', name: 'app_author_page_0-1')]
    public function appAuthorPage0Or1(string $usernameClean) : Response
    {
        // no username is "." or "..", phpBB wants 3 characters (min_name_chars), and in a path the browser resolves
        // them away: the redirect led elsewhere (/utenti/../1 to the homepage), and Symfony's router refuses to
        // generate it since 8.1.12 (an exception, or in production an empty URL and a 500)
        if( in_array($usernameClean, ['.', '..'], true) ) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToRoute('app_author', ["usernameClean" => $usernameClean], Response::HTTP_MOVED_PERMANENTLY);
    }


    #[Route('/' . self::SECTION_SLUG . '/{usernameClean}/{page<[1-9]+[0-9]*>}', name: 'app_author')]
    public function index(string $usernameClean, ?int $page = null) : Response
    {
        $page = empty($page) ? 1 : $page;

        if( !$this->isCachable(true) ) {

            $buildHtmlResult = $this->buildHtml($usernameClean, $page);
            return is_string($buildHtmlResult) ? new Response($buildHtmlResult) : $buildHtmlResult;
        }

        // namespaced, so it can't collide with a tag whose slug-id equals this username (#31)
        $cacheKey = $this->buildViewCacheKey('author', $usernameClean, $page);

        $buildHtmlResult =
            $this->cache->get( $this->addImageFormat($cacheKey), function(ItemInterface $cacheItem) use($usernameClean, $page) {

                $buildHtmlResult = $this->buildHtml($usernameClean, $page);

                if( is_string($buildHtmlResult) ) {

                    $authorCacheKey = $this->mainAuthor->getCacheKey();
                    $cacheItem->expiresAfter(static::CACHE_DEFAULT_EXPIRY);
                    $cacheItem->tag(["authors", "app_author", $authorCacheKey, "{$authorCacheKey}_page_$page"]);

                } else {

                    $cacheItem->expiresAfter(-1);
                }

                return $buildHtmlResult;
            });

        return is_string($buildHtmlResult) ? new Response($buildHtmlResult) : $buildHtmlResult;
    }


    protected function buildHtml(string $usernameClean, int $page) : string|Response
    {
        $this->mainAuthor = $user =
            $this->factory->createUser()->loadByusernameClean($usernameClean);

        //
        $currentUser            = $this->getCurrentUser();
        $authorIsCurrentUser    = $user->getId() == $currentUser?->getId();
        $currentUserIsEditor    = $currentUser?->isEditor() ?? false;

        if($authorIsCurrentUser) {
           $changeBioUrl = $this->factory->createArticle()->load(Article::ID_AUTHOR_GUIDE_SIGN_ARTICLES)->getUrl();
        }


        // editors see every article, regardless of the publishing status (🛡️ no-cache: logged-in users skip the cache)
        $authorArticles = $currentUserIsEditor ? $user->getArticles($page) : $user->getArticlesPublished($page);

        try {
            $oPages =
                $this->paginator
                    ->setBaseUrl( $user->getUrl() )
                    ->buildByTotalItems($page, $authorArticles->countTotalBeforePagination() );

        } catch(PaginatorOverflowException $ex) {

            $lastPageUrl = $user->getUrl( $ex->getMaxPage() );
            return $this->redirect($lastPageUrl);
        }


        $metaTitle  = "Articoli, guide e news a cura di " . $user->getFullName();
        $metaTitle .= $page < 2 ? '' : " - pagina $page";

        return
            $this->twig->render('user/author.html.twig', [
                'metaTitle'             => $metaTitle,
                'metaDescription'       => $metaTitle,
                'metaCanonicalUrl'      => $user->getUrl($page),
                'metaPageImageUrl'      => $user->getAvatarUrl(),
                'activeMenu'            => null,
                'FrontendHelper'        => $this->frontendHelper,
                'Author'                => $user,
                'authorIsCurrentUser'   => $authorIsCurrentUser,
                'currentUserIsEditor'   => $currentUserIsEditor,
                'changeBioUrl'          => $changeBioUrl ?? null,
                'Articles'              => $authorArticles,
                'Pages'                 => $authorArticles->count() > 0 ? $oPages : null,
                'currentPage'           => $page,
                // the cached copy is built only for logged-out visitors (isCachable(true)), so it always has the ads
                'hasAds'                => $this->hasAdsForCurrentUser()
            ]);
        }
}
