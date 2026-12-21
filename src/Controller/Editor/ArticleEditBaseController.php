<?php
namespace App\Controller\Editor;

use App\Controller\BaseController;
use App\Service\Cms\Article;
use App\Service\Cms\ArticleEditor;
use App\Service\Factory;
use App\Service\FrontendHelper;
use App\Service\Mailer;
use App\Service\Sentinel\ArticleSentinel;
use DateTimeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Twig\Environment;

use function Symfony\Component\Clock\now;


abstract class ArticleEditBaseController extends BaseController
{
    public function __construct(
        #[\Override]
        protected Factory $factory, #[\Override] protected TagAwareCacheInterface $cache,
        protected ArticleEditor $articleEditor, protected ArticleSentinel $sentinel,
        RequestStack $requestStack,
        #[\Override]
        protected FrontendHelper $frontendHelper, #[\Override] protected CsrfTokenManagerInterface $csrfTokenManager,
        #[\Override]
        protected Environment $twig
    )
    {
        $this->request = $requestStack->getCurrentRequest();
    }


    protected function loadArticleEditor(int $articleId) : ArticleEditor
    {
        $this->ajaxOnly();

        $this->loginRequired();

        $this->articleEditor->load($articleId);

        $this->sentinel
            ->setArticle($this->articleEditor)
            ->enforceCanEdit();

        return $this->articleEditor;
    }


    protected function handleNotification(Mailer $mailer, string &$jsonOkMessage) : static
    {
        $sent =
            $mailer
                ->block(false)
                ->sendIfHasToRecipients();

        if($sent) {
            $jsonOkMessage .= ". 📨 Email di notifica inviata a " . $this->formatRecipientNames($mailer->getTo());
        }

        $arrCc = $mailer->getCc();
        if( $sent && !empty($arrCc) ) {
            $jsonOkMessage .= " (e in CC a te, " . $this->formatRecipientNames($arrCc) . ")";
        }

        return $this;
    }


    /**
     * Comma-join recipient display names, HTML-escaped. Those names are decoded phpBB usernames
     * (User::getUsername() runs HtmlProcessorBase::decode(), so stored-encoded markup comes back
     * live) and this message is rendered by the editor status bar with jQuery .html() — so an
     * unescaped username such as `<img src=x onerror=…>` would execute in the publishing editor's
     * session (security-audit #30; phpBB's validate_username forbids quotes but not angle brackets).
     */
    protected function formatRecipientNames(array $recipients) : string
    {
        return implode(', ', array_map(
            fn(Address $recipient) => htmlspecialchars($recipient->getName(), ENT_QUOTES),
            $recipients
        ));
    }


    protected function jsonOKResponse(string $okMessage, array $arrMoreJson = []) : JsonResponse
    {
        $arrData = [
            "Article"           => $this->articleEditor,
            "Sentinel"          => $this->sentinel,
            "CurrentUser"       => $this->getCurrentUser(),
            // the following guides are required by article/files.html.twig
            'BitTorrentGuide'   => $this->factory->createArticle()->load(Article::ID_BITTORRENT_GUIDE),
            'EmuleGuide'        => $this->factory->createArticle()->load(Article::ID_EMULE_GUIDE)
        ];

        return $this->json([
            "message"       => "✅ OK! $okMessage - " . now()->format('Y-m-d H:i:s'),
            "path"          => $this->articleEditor->getUrl(UrlGeneratorInterface::RELATIVE_PATH),
            "title"         => $this->articleEditor->getTitle(),
            "strip"         => $this->twig->render('article/meta-strip.html.twig', $arrData),
            "views"         => $this->articleEditor->getViews(false),
            "commentsNum"   => $this->articleEditor->getCommentsNum(false),
            "files"         => $this->twig->render('article/files.html.twig', $arrData),
            "tags"          => $this->twig->render('article/tags.html.twig',$arrData),
            "bios"          => $this->twig->render('article/authors-bio.html.twig', $arrData),
            // the AI badge follows the "Uso AI" menu, the others the tags
            "badges"        => $this->twig->render('article/badges.html.twig', $arrData),
        ] + $arrMoreJson);
    }


    protected function clearCachedArticle(?DateTimeInterface $previousPublishedAt = null, ?array $arrPreviousTags = null, ?array $arrPreviousAuthors = null) : static
    {
        $publishedAt        = $this->articleEditor->getPublishedAt();
        $arrTagsToDelete    = [];

        if(
            (
                !empty($previousPublishedAt) &&
                $previousPublishedAt >= now('-30 days') &&
                $previousPublishedAt <= now()
            ) ||
            (
                !empty($publishedAt) &&
                $publishedAt >= now('-30 days') &&
                $publishedAt <= now()
            )
        ) {
            $arrTagsToDelete = ['app_home_page_1', 'app_feed', 'app_news_page_1'];

            $arrArticleTags = array_merge($arrPreviousTags ?? [], $this->articleEditor->getTags());
            foreach($arrArticleTags as $tag) {
                $arrTagsToDelete[] = $tag->getCacheKey() . '_page_1';
            }

            $arrArticleAuthors = array_merge($arrPreviousAuthors ?? [], $this->articleEditor->getAuthors());
            foreach($arrArticleAuthors as $author) {
                $arrTagsToDelete[] = $author->getCacheKey() . '_page_1';
            }
        }

        $arrTagsToDelete = array_merge([$this->articleEditor->getCacheKey(), 'app_views'], $arrTagsToDelete);

        $this->cache->invalidateTags($arrTagsToDelete);

        return $this;
    }
}
