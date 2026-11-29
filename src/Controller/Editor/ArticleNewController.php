<?php
namespace App\Controller\Editor;

use App\Enum\ArticleFormat;
use App\Exception\InvalidEnumException;
use App\Service\Cms\Article;
use App\Service\Cms\Badge;
use App\Service\Cms\Tag;
use App\Service\User;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TypeError;


class ArticleNewController extends ArticleEditBaseController
{
    const string TITLE_FIELD_NAME       = 'new-article-title';
    const string FORMAT_FIELD_NAME      = 'new-article-format';
    const string AI_CHECKBOX_FIELD_NAME = 'ai';
    const string CSRF_TOKEN_ID          = self::TITLE_FIELD_NAME;


    #[Route('/scrivi', name: 'app_article_new', methods: ['GET'])]
    public function new() : Response
    {
        $currentUser = $this->getCurrentUser();

        if( empty($currentUser) ) {

            $templateFilename       = 'new-logged-out';
            $arrSideArticlesSlices  = null;

        } else {

            $templateFilename   = 'new';
            $sideArticles       = $this->factory->createArticleCollection()->loadLatestUpdatedListable();

            $numArticlesPerSlide= 7;
            $numSlides          = ceil( $sideArticles->count() / $numArticlesPerSlide );

            $arrSideArticlesSlices  = [];
            for($i = 0; $i < $numSlides; $i++) {

                $arrSideArticlesSlices[$i] =
                    $sideArticles->getItems($numArticlesPerSlide, $numArticlesPerSlide*$i, false, false);
            }
        }

        return $this->render("article/editor/$templateFilename.html.twig", [
            'metaTitle'                     => 'Scrivi nuovo articolo',
            'metaCanonicalUrl'              => $this->generateUrl('app_article_new', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'activeMenu'                    => '',
            'FrontendHelper'                => $this->frontendHelper,
            'ArticleHowTo'                  => $this->factory->createArticle()->load(Article::ID_AUTHOR_GUIDE_ARTICLE_INSERT),
            'currentUserUrl'                => $currentUser?->getUrl(),
            'currentUserArticlesNum'        => $currentUser?->getArticlesNum(),
            'CurrentUserDraftArticles'      => $currentUser?->getArticlesDraft(),
            'CurrentUserInReviewArticles'   => $currentUser?->getArticlesInReview(),
            'CurrentUserPublishedArticles'  => $currentUser?->getArticlesLatestPublished(),
            'CurrentUserKoArticles'         => $currentUser?->getArticlesKo(),
            'currentUserIsEditor'           => $currentUser?->isEditor() ?? false,
            'SideArticlesSlices'            => $arrSideArticlesSlices,
            'Views'                         => $this->frontendHelper->getViews()->get(['bozze', 'finiti']),
            //
            'titleFieldName'                => static::TITLE_FIELD_NAME,
            'formatFieldName'               => static::FORMAT_FIELD_NAME,
            'formatArticle'                 => ArticleFormat::ARTICLE->value,
            'formatNews'                    => ArticleFormat::NEWS->value,
            'formatActionSponsor'           => Article::FORMAT_ACTION_SPONSOR,
            'csrfTokenFieldName'            => static::CSRF_TOKEN_PARAM_NAME,
            'csrfToken'                     => $this->csrfTokenManager->getToken(static::CSRF_TOKEN_ID)->getValue(),
            'hasAds'                        => $this->hasAdsForCurrentUser()
        ]);
    }


    #[Route('/scrivi/salva',  name: 'app_article_new_submit', methods: ['POST'])]
    public function submit() : Response
    {
        $this->loginRequired();

        $this->validateCsrfToken();

        $newArticleTitle = $this->request->request->get(static::TITLE_FIELD_NAME);

        $this->articleEditor->setTitle($newArticleTitle);

        $articles =
            $this->factory->createArticleCollection()->loadByComparableSearch(
                $this->articleEditor->getTitleComparable(), 'title'
            );

        if( $articles->count() ) {
            return $this->redirect( $articles->first()->getUrl() );
        }


        $newArticleFormat = $this->request->request->get(static::FORMAT_FIELD_NAME);

        if(
            $this->getCurrentUser()?->isEditor() &&
            $newArticleFormat == Article::FORMAT_ACTION_SPONSOR
        ) {

            $newArticleFormat = ArticleFormat::NEWS;
            $newArticleAuthor = $this->factory->createUser()->load(User::ID_SYSTEM);

            $this->articleEditor->allowExtendedHtml();

            $this->articleEditor->setTags([
                $this->factory->createTag()->load(Tag::ID_SPONSOR),
                $this->factory->createTag()->load(Tag::ID_GAMES),
                $this->factory->createTag()->load(Tag::ID_CRYPTOCURRENCIES),
                $this->factory->createTag()->load(Tag::ID_WINDOWS),
                $this->factory->createTag()->load(Tag::ID_SECURITY),
            ], $newArticleAuthor);

        } else {

            $newArticleAuthor = $this->sentinel->getCurrentUserAsAuthor();
            // anyone else's 22 is refused here, as any value that is no format (security-audit #42). The form offers
            // only its formats: another value, or one that is no number, is a hand-made request, the client's mistake
            try {
                $newArticleFormat = ArticleFormat::fromInput($newArticleFormat);

            } catch(InvalidEnumException|TypeError $ex) {
                throw new BadRequestHttpException("Invalid format for the article", $ex);
            }
        }


        $this->articleEditor
            ->setFormat($newArticleFormat)
            ->addAuthor($newArticleAuthor)
            ->autotag($newArticleAuthor);

        if( $this->request->request->get(static::AI_CHECKBOX_FIELD_NAME) ) {

            $aiBadge = $this->factory->createBadge()->load(Badge::ID_AI);
            $this->articleEditor->addBadge($aiBadge, $newArticleAuthor);
        }

        $this->articleEditor->save();

        return $this->redirect( $this->articleEditor->getUrl() );
    }
}
