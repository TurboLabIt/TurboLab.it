<?php
namespace App\Service;

use App\Service\Cms\Article;
use App\Service\Cms\Tag;
use App\ServiceCollection\Cms\ArticleCollection;
use App\ServiceCollection\Cms\TagCollection;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


class FrontendHelper
{
    protected ArticleCollection $guidesForAuthors;
    protected TagCollection $categories;


    public function __construct(protected UrlGeneratorInterface $urlGenerator, protected Factory $factory) {}


    //<editor-fold defaultstate="collapsed" desc="*** 🔗 Newsletter, Feed, Social links ***">
    public function getRegisterUrl(?string $redirectToUrl = '') : string
    {
        return $this->factory->getForumUrlGenerator()->generateRegisterUrl($redirectToUrl);
    }


    public function getForgotPasswordUrl() : string
    {
        return $this->factory->getForumUrlGenerator()->generateForgotPasswordUrl();
    }


    public function getUcpUrl() : string
    {
        return $this->factory->getForumUrlGenerator()->generateUcpUrl();
    }


    public function getNewsletterHowToUrl() : string
    {
        return $this->factory->createArticle()->load(Article::ID_NEWSLETTER)->getUrl();
    }


    public function getFollowUsLinks() : array
    {
        return
            [
                "register"  => $this->buildLink(
                    "Forum e newsletter", $this->getRegisterUrl(), false,
                    'build/images/social-icons/email.svg', 'fa-solid fa-user-group'
                ),
                "rss"       => $this->buildLink(
                    "Feed RSS", $this->urlGenerator->generate('app_feed'), false,
                    'build/images/social-icons/rss.svg', 'fa fa-square-rss'
                ),
                'youtube'   => $this->buildLink("YouTube", 'https://www.youtube.com/c/turbolabit?sub_confirmation=1'),
                'google'    => $this->buildLink(
                    "Aggiungici ai preferiti di Google", 'https://www.google.com/preferences/favorites?q=turbolab.it', true,
                    'build/images/social-icons/google.svg', 'fab fa-google'
                ),
                'telegram'  => $this->buildLink("Telegram", 'https://t.me/turbolab'),
                'facebook'  => $this->buildLink("Facebook", 'https://www.facebook.com/TurboLab.it'),
                'x'         => $this->buildLink(
                    "X (Twitter)", 'https://twitter.com/TurboLabIt', true,
                    'build/images/social-icons/x-twitter.svg', 'fab fa-x-twitter'
                ),
                'github'    => $this->buildLink("GitHub", 'https://github.com/TurboLabIt/'),
                'linkedin'  => $this->buildLink("LinkedIn", 'https://linkedin.com/company/turbolabit')
            ];
    }


    public function getInCaseOfDownSocialLinks() : array
    {
        return
            array_intersect_key($this->getFollowUsLinks(), array_flip([
                'telegram', 'facebook', 'x'
            ]));
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🗂️ Nav menu ***">
    public function getNavCategories() : array
    {
        return array_merge( $this->getNavTopCategories(), $this->getNavOtherCategories() );
    }


    public function getNavTopCategories() : array
    {
        $arrNavItems = $this->buildNavCategories(TagCollection::TOP_CATEGORIES);

        $arrNavItems["news"] =
            $this->buildLink(
                "News", $this->urlGenerator->generate('app_news'), false,
                null, "fa-solid fa-newspaper", "news"
            );

        return $arrNavItems;
    }


    public function getNavOtherCategories() : array
    {
        return $this->buildNavCategories(TagCollection::NAV_OTHER_CATEGORIES);
    }


    protected function buildNavCategories(array $arrCategoryIds) : array
    {
        $this->categories ??= $this->factory->createTagCollection()->loadCategories();

        $arrTopCategories = $this->categories->getFilteredData( fn(Tag $tag) => in_array($tag->getId(), $arrCategoryIds) );

        $arrNavItems = [];
        foreach($arrTopCategories as $tag) {

            $id = (string)$tag->getId();
            $arrNavItems[$id] =
                $this->buildLink(
                    $tag->getNavTitle(), $tag->getUrl(), false, null,
                    $tag->getFontAwesomeIcon(), $tag->getSlug()
                );
        }

        return $arrNavItems;
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** Articles ***">
    public function getGuidesForAuthors() : ArticleCollection
    {
        return $this->guidesForAuthors ??= $this->factory->createArticleCollection()->loadGuidesForAuthors();
    }
    //</editor-fold>


    protected function buildLink(
        string $name, string $url, bool $blank = true, ?string $iconFileName = null,
        null|string|array $faIcon = null, ?string $activeMenu = null
    ) : array
    {
        if( empty($faIcon) ) {
            $faIcon = 'fab fa-' . mb_strtolower($name);
        }

        if( !is_array($faIcon) ) {
            $faIcon = [$faIcon];
        }

        return [
            'name'          => $name,
            'icon'          => $iconFileName ?? ( 'build/images/social-icons/' . mb_strtolower($name) . '.svg' ),
            "fa"            => $faIcon,
            "url"           => $url,
            "blank"         => $blank,
            "activeMenu"    => $activeMenu,
        ];
    }


    public function getViews() : Views { return $this->factory->getViews(); }
}
