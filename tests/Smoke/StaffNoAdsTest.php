<?php
namespace App\Tests\Smoke;

use App\Controller\BaseController;
use App\Service\User;
use App\Tests\BaseT;
use Symfony\Component\DomCrawler\Crawler;


/**
 * Staff (editors) get no ads on the pages built for their viewer: BaseController::hasAdsForCurrentUser() on the author
 * pages, /info, /statistiche, search, the calendar, /scrivi and the two maintenance pages, the article's own !canEdit()
 * on an article. A registered user who isn't staff gets them there, as a logged-out visitor does.
 *
 * The pages the view cache shares among all visitors (the homepage, /news, tags, views) keep them for staff too: there
 * the copy would keep the choice of whoever built it, and a staff visit right after a publish would leave the page
 * ad-free for everyone. The test env never caches, so a page that started varying by viewer would only show up here.
 *
 * BaseT::browse() restarts the client, which drops the login: pages go through openKeepingCookies()
 */
class StaffNoAdsTest extends BaseT
{
    public function testStaffGetNoAdsOnThePagesBuiltForThem() : void
    {
        // ID_DEFAULT_ADMIN is a founder (user_type 3) ➡ ROLE_ADMIN + ROLE_EDITOR
        $this->loginAndCheckIt(User::ID_DEFAULT_ADMIN);

        $arrUrls = $this->pagesBuiltForTheViewer();
        $arrUrls['an article, which staff can edit'] = static::getArticleWithAds()->getUrl();

        foreach($arrUrls as $pageName => $url) {
            foreach($this->countAdParts( $this->openKeepingCookies($url) ) as $part => $count) {
                $this->assertSame(0, $count, "Staff must get no ads on $pageName ($url), yet it carries $part");
            }
        }
    }


    public function testLoggedOutVisitorsGetTheAds() : void
    {
        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');

        $this->assertAdsOn($this->pagesBuiltForTheViewer(), 'a logged-out visitor');
    }


    public function testRegisteredUsersWhoAreNotStaffGetTheAds() : void
    {
        // ID_TESTER is a plain REGISTERED phpBB user: no ADMINISTRATORS/TLI-Staff/GLOBAL_MODERATORS, user_type 0
        $this->loginAndCheckIt(User::ID_TESTER);
        $this->assertAdsOn($this->pagesBuiltForTheViewer(), 'a registered user who is not staff');
    }


    public function testStaffStillGetTheAdsOnThePagesCachedForEveryone() : void
    {
        $this->loginAndCheckIt(User::ID_DEFAULT_ADMIN);

        $this->assertAdsOn([
            'the homepage'  => $this->generateUrl('app_home'),
            '/news'         => $this->generateUrl('app_news'),
            'a tag page'    => static::getTag()->getUrl(),
            'a views page'  => $this->generateUrl('app_views_multi', ['slug' => 'tendenza']),
        ], 'staff, on a page the view cache shares among all visitors (it must not vary by viewer)');
    }


    /** the pages that pass hasAdsForCurrentUser() */
    private function pagesBuiltForTheViewer() : array
    {
        return [
            'an author page'        => static::getUser(User::ID_DEFAULT_ADMIN)->getUrl(),
            '/info'                 => $this->generateUrl('app_info'),
            '/statistiche'          => $this->generateUrl('app_stats'),
            'search'                => $this->generateUrl('app_search', ['termToSearch' => 'windows']),
            'the calendar'          => $this->generateUrl('app_calendar'),
            '/scrivi'               => $this->generateUrl('app_article_new'),
            'the files to check'    => $this->generateUrl('app_file_need-fixing'),
            'the orphan images'     => $this->generateUrl('app_image_orphans'),
        ];
    }


    private function assertAdsOn(array $arrUrls, string $viewer) : void
    {
        foreach($arrUrls as $pageName => $url) {
            foreach($this->countAdParts( $this->openKeepingCookies($url) ) as $part => $count) {
                $this->assertGreaterThan(0, $count, "$pageName ($url) must carry $part for $viewer");
            }
        }
    }


    private function openKeepingCookies(string $url) : Crawler
    {
        $crawler = static::$client->request('GET', $url);
        $this->assertResponseIsSuccessful("Failing URL: $url");
        return $crawler;
    }


    // a login that didn't take would pass the registered user's test and fail the staff ones for the wrong reason
    private function loginAndCheckIt(int $userId) : void
    {
        $this->loginBrowserAs($userId);

        $this->assertCount(
            1, $this->openKeepingCookies( $this->generateUrl('app_article_new') )
                ->filter('input[name="' . BaseController::CSRF_TOKEN_PARAM_NAME . '"]'),
            "The login of user $userId did not authenticate: /scrivi rendered the logged-out template"
        );
    }
}
