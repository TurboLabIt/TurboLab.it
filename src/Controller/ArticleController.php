<?php
namespace App\Controller;

use App\Enum\ArticleFormat;
use App\Service\Cms\Article;
use App\Service\Cms\Image;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\ItemInterface;


class ArticleController extends BaseController
{
    const int CACHE_DEFAULT_EXPIRY = 60 * 240; // 4 hours
    protected Article $mainArticle;


    #[Route('/{tagSlugDashId<[^/]*-[1-9]+[0-9]*>}/{articleSlugDashId<[^/]*-[1-9]+[0-9]*>}', name: 'app_article')]
    public function index(string $tagSlugDashId, string $articleSlugDashId) : Response
    {
        if( !$this->isCachable(true) ) {

            $buildHtmlResult = $this->buildHtml($tagSlugDashId, $articleSlugDashId);
            return is_string($buildHtmlResult) ? new Response($buildHtmlResult) : $buildHtmlResult;
        }

        $cacheKey = $this->buildViewCacheKey('article', $tagSlugDashId, $articleSlugDashId);

        $buildHtmlResult =
            $this->cache->get($cacheKey, function(ItemInterface $cacheItem) use($tagSlugDashId, $articleSlugDashId) {

                $buildHtmlResult = $this->buildHtml($tagSlugDashId, $articleSlugDashId);

                if( is_string($buildHtmlResult) ) {

                    $cacheItem->expiresAfter(static::CACHE_DEFAULT_EXPIRY);
                    $cacheItem->tag(["articles", $this->mainArticle->getCacheKey()]);

                } else {

                    $cacheItem->expiresAfter(-1);
                }

                return $buildHtmlResult;
            });

        return is_string($buildHtmlResult) ? new Response($buildHtmlResult) : $buildHtmlResult;
    }


    protected function buildHtml(string $tagSlugDashId, string $articleSlugDashId) : string|Response
    {
        $this->mainArticle = $article = $this->factory->createArticle()->loadBySlugDashIdComplete($articleSlugDashId);

        $articleRealUrl = $article->checkRealUrl($tagSlugDashId, $articleSlugDashId);
        if( !empty($articleRealUrl) ) {
            return $this->redirect($articleRealUrl, Response::HTTP_MOVED_PERMANENTLY);
        }


        $isEditable = $article->isEditable();

        if( $isEditable ) {

            $idAuthorGuideInsert =
                match( $article->getFormat() ) {
                    ArticleFormat::ARTICLE  => Article::ID_AUTHOR_GUIDE_ARTICLE_INSERT,
                    ArticleFormat::NEWS     => Article::ID_AUTHOR_GUIDE_NEWS_INSERT,
                    default                 => null
                };

            $authorGuideInsert = $this->factory->createArticle()->load($idAuthorGuideInsert);

        } else {

            $authorGuideInsert = null;
        }

        $sentinel = $this->factory->createArticleSentinel($article);

        $html =
            $this->twig->render('article/index.html.twig', [
                'cmsId'                 => $article->getId(),
                'cmsType'               => $article->getClass(),
                'Sentinel'              => $sentinel,
                'metaTitle'             => $article->getTitleWithFreshUpdatedAt(),
                'metaDescription'       => $article->getAbstract(),
                'metaCanonicalUrl'      => $article->getUrl(),
                'metaOgType'            => 'article',
                'metaPageImageUrl'      => $article->getSpotlightOrDefaultMetaUrl(Image::SIZE_MAX),
                'metaRobots'            => $article->getMetaRobots(),
                'activeMenu'            => $article->getActiveMenu(),
                'FrontendHelper'        => $this->frontendHelper,
                'CurrentUser'           => $this->getCurrentUser(),
                'ArticleFormats'        => [
                    ArticleFormat::ARTICLE->value   => 'Articolo, guida, recensione',
                    ArticleFormat::NEWS->value      => 'Notizia, segnalazione'
                ],
                'Article'               => $article,
                'AuthorGuideInsert'     => $authorGuideInsert,
                'FileFormats'           => $isEditable ? $this->factory->createFileCollection()->getFormats() : null,
                // the following guides are required by article/files.html.twig
                'BitTorrentGuide'       => $this->factory->createArticle()->load(Article::ID_BITTORRENT_GUIDE),
                'EmuleGuide'            => $this->factory->createArticle()->load(Article::ID_EMULE_GUIDE),
                'commentsLoadingUrl'    => $article->getCommentsAjaxLoadingUrl(),
                'SideArticles'          => $this->factory->createArticleCollection()->loadSideBarOf($article),
                // show_ads: the article's own switch, kept from TLI1 (no UI): off where no ad may run
                'hasAds'                => $article->showAds() && !$sentinel->canEdit()
            ]);

        if( $article->isDraft() ) {
            // return "503, maintenance" + prevent caching
            return new Response($html, Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => 3600 * 24]);
        }

        if( $article->isKo() ) {
            // return "410, gone" + prevent caching
            return new Response($html, Response::HTTP_GONE);
        }

        return $html;
    }


    #[Route('/{id<[1-9]+[0-9]*>}', name: 'app_article_shorturl')]
    public function shortUrl(int $id) : Response
    {
        $article = $this->factory->createArticle()->load($id);
        return $this->redirect($article->getUrl(), Response::HTTP_MOVED_PERMANENTLY);
    }


    #[Route('/commenti/{articleId<[1-9]+[0-9]*>}', name: 'app_article_comments_legacy')]
    public function legacyCommentsUrl(int $articleId) : Response
    {
        $article = $this->factory->createArticle()->load($articleId);
        $target = $article->getCommentsUrl() ?? $article->getUrl();
        return $this->redirect($target, Response::HTTP_MOVED_PERMANENTLY);
    }
}
