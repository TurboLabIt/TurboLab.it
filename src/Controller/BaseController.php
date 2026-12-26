<?php
namespace App\Controller;

use App\Entity\PhpBB\User as UserEntity;
use App\Exception\AjaxOnlyException;
use App\Exception\NotImplementedException;
use App\Service\Cms\Image;
use App\Service\Cms\Paginator;
use App\Service\Factory;
use App\Service\FrontendHelper;
use App\Service\User;
use Error;
use Exception;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use TurboLabIt\BaseCommand\Traits\EnvTrait;
use Twig\Environment;


abstract class BaseController extends AbstractController
{
    const int CACHE_DEFAULT_EXPIRY      = 60 * 10; // 10 minutes
    const string CACHE_WARMER_HEADER    = "x-tli-cache-warmer";
    const ?string CSRF_TOKEN_ID         = null;
    const string CSRF_TOKEN_PARAM_NAME  = '_csrf_token';

    protected bool $cacheIsDisabled = false;
    protected Request $request;

    use EnvTrait;

    public function __construct(
        protected Factory $factory, protected Paginator $paginator,
        RequestStack $requestStack, protected TagAwareCacheInterface $cache,
        protected FrontendHelper $frontendHelper,
        protected Environment $twig, protected CsrfTokenManagerInterface $csrfTokenManager
    )
    {
        $this->request = $requestStack->getCurrentRequest();
    }


    /**
     * Narrows Symfony's ?UserInterface: phpBBCookiesAuthenticator is the only authenticator,
     * so the token can only ever hold a phpBB User entity (App\Service\User is getCurrentUser()).
     */
    #[\Override]
    protected function getUser() : ?UserEntity
    {
        $user = parent::getUser();
        return $user instanceof UserEntity ? $user : null;
    }

    protected function getCurrentUser() : ?User { return $this->factory->getCurrentUser(); }

    protected function getCurrentUserAsAuthor() : ?User { return $this->factory->getCurrentUserAsAuthor(); }

    protected function loginRequired() : static
    {
        if( empty( $this->getCurrentUser() ) ) {
            throw new AccessDeniedException("Per accedere a questa risorsa devi eseguire login");
        }

        return $this;
    }


    /**
     * Staff (editors) get no ads. Only for the 'hasAds' of a page built for its logged-in viewer, uncached or behind
     * isCachable(true): a page the view cache shares among all visitors (the homepage, /news, tags, views) would keep
     * the choice of whoever built it, and a staff visit right after a publish would leave it ad-free for everyone.
     * That's also why a page that passes no hasAds gets the ads (templates/ads/clickio/*)
     */
    protected function hasAdsForCurrentUser() : bool
    {
        return !( $this->getCurrentUser()?->isEditor() ?? false );
    }


    protected function tliStandardControllerResponse(array $arrCacheTags, ?int $page, ?callable $fxBuildHtml = null) : Response
    {
        $page = empty($page) ? 1 : $page;

        if( !$this->isCachable() ) {

            $buildHtmlResult = empty($fxBuildHtml) ? $this->buildHtmlNumPage($page) : $fxBuildHtml($page);
            return is_string($buildHtmlResult) ? new Response($buildHtmlResult) : $buildHtmlResult;
        }

        $cacheKey = array_first($arrCacheTags) . '_page_' . $page;

        $buildHtmlResult =
            $this->cache->get( $this->addImageFormat($cacheKey), function(ItemInterface $cacheItem) use($cacheKey, $fxBuildHtml, $page, $arrCacheTags) {

                $buildHtmlResult = empty($fxBuildHtml) ? $this->buildHtmlNumPage($page) : $fxBuildHtml($page);

                if( is_string($buildHtmlResult) ) {

                    $cacheItem->expiresAfter(static::CACHE_DEFAULT_EXPIRY);
                    $cacheItem->tag( array_merge([$cacheKey], $arrCacheTags ) );

                } else {

                    $cacheItem->expiresAfter(-1);
                }

                return $buildHtmlResult;
            });

        return is_string($buildHtmlResult) ? new Response($buildHtmlResult) : $buildHtmlResult;
    }


    protected function isCachable(bool $notIfLoggedIn = false) : bool
    {
        if( $this->cacheIsDisabled ) {
           return false;
        }

        if( $notIfLoggedIn && !empty($this->getUser()?->getId()) ) {
            return false;
        }

        $isLocal =
            !filter_var(
                $this->request->getClientIp(), FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );

        $isCacheWarmer = !empty( $this->request->headers->get(static::CACHE_WARMER_HEADER) );

        if( $isLocal && $isCacheWarmer ) {
            return true;
        }

        if( $this->isDevOrTest() ) {
            return false;
        }

        return true;
    }


    protected function buildHtmlNumPage(?int $page) : Response|string
    {
        throw new NotImplementedException(
            "BaseController::buildHtmlNumPag() requires a specific implementation in each controller"
        );
    }


    /**
     * Build a cache key namespaced per controller. The view caches (author/tag/article/…) share the
     * one autowired pool, so a key built straight from URL segments lets different pages collide:
     * an author named "windows-10" and the "windows-10" tag both produced "windows-10/$page" and
     * poisoned each other's entry (security-audit #31). The literal namespace prefix keeps
     * controllers' keys distinct; "." joins the parts in place of the reserved "/".
     *
     * Each part is percent-encoded: a URL segment can hold any character but "/", the others PSR-6
     * reserves in a key ({}()\@:) included (usernames with an "@" exist), and Symfony Cache checks
     * every key since 8.1.12, where 8.1.11 did it inside an assert(), compiled out in prod with
     * zend.assertions=-1: such a page would answer 500. A slug keeps its key, two parts never share one.
     */
    protected function buildViewCacheKey(string $namespace, int|string ...$parts) : string
    {
        return $namespace . '.' . implode('.', array_map(fn(int|string $part) => rawurlencode((string)$part), $parts));
    }


    /**
     * One cached copy serves every visitor, but the images of a page have their address in the best format the client
     * accepts: a copy for each format, or whoever opens the page first chooses for everybody until it expires (a client
     * that accepts PNG only left an article with 5.9 MB of images instead of 0.16). For the key of the item, never for
     * its tags: clearing one must empty all the copies
     */
    protected function addImageFormat(string $cacheKey) : string
    {
        return $cacheKey . '.' . Image::getClientSupportedBestFormat()->value;
    }


    protected function ajaxOnly() : void
    {
        if( $this->isDevOrTest() ) {
            return;
        }

        $bypassToken = $this->getParameter('bypass_ajax_only_check_token');

        if(
            !empty($bypassToken) &&
            hash_equals($bypassToken, (string)$this->request->headers->get('bypass-ajax-only-check-token'))
        ) {
            return;
        }


        if( !$this->request->isXmlHttpRequest() ) {
            throw new AjaxOnlyException();
        }
    }


    protected function validateCsrfToken(?string $errorMessage = null, null|int|string $tokenId = null, ?string $tokenParamName = null) : void
    {
        $tokenParamName ??= static::CSRF_TOKEN_PARAM_NAME;
        $csrfToken = $this->request->request->get($tokenParamName) ?? $this->request->query->get($tokenParamName);

        $tokenId ??= static::CSRF_TOKEN_ID;
        $oToken = new CsrfToken($tokenId, $csrfToken);

        if( !$this->csrfTokenManager->isTokenValid($oToken) ) {

            $errorMessage ??= 'Verifica di sicurezza CSRF fallita. Prova di nuovo';
            throw $this->createAccessDeniedException($errorMessage);
        }
    }


    protected function textErrorResponse(Exception|Error $ex, ?string $emoji = '🚨') : Response
    {
        if( method_exists($ex, 'getStatusCode') ) {

            $statusCode = $ex->getStatusCode();

        } elseif($ex instanceof AccessDeniedException) {

            $statusCode = $ex->getCode();

        } elseif( $ex instanceof RequestExceptionInterface ) {

            // a request Symfony itself refuses to read (a list where one value was due, a suspicious host...): the
            // client's mistake, as HttpKernel answers it when nobody catches it
            $statusCode = Response::HTTP_BAD_REQUEST;

        } else {

            $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
        }

        $message = $ex->getMessage() ?: 'Internal Server Error';
        $message = trim($message);
        $message = trim($emoji . " " . $message);

        $response = new Response($message, $statusCode);
        $response->headers->set('Content-Type', 'text/plain');

        return $response;
    }
}
