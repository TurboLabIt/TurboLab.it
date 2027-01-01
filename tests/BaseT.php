<?php
namespace App\Tests;

use App\Entity\Cms\Article as ArticleEntity;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Security\phpBBCookiesAuthenticator;
use App\Service\Cms\Article;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\ArticleUrlGenerator;
use App\Service\Cms\File;
use App\Service\Cms\FileUrlGenerator;
use App\Service\Cms\Paginator;
use App\Service\Cms\Tag;
use App\Service\Cms\TagUrlGenerator;
use App\Service\Factory;
use App\Service\HtmlProcessorForDisplay;
use App\Service\Mailer;
use App\Service\User;
use App\Entity\PhpBB\User as UserEntity;
use App\ServiceCollection\Cms\ArticleCollection;
use App\ServiceCollection\Cms\TagCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Meilisearch\Bundle\SearchManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TurboLabIt\BaseCommand\Service\ProjectDir;
use Twig\Environment;


abstract class BaseT extends WebTestCase
{
    const string ARTICLE_QUALITY_TEST_STORED_TITLE =
        '🧪 Come svolgere test automatici su TurboLab.it (verifica dell\'impianto & "collaudo") | @ & ' .
        'òàùèéì # § |!"£$%&/()=?^ < > "double-quoted" \'single quoted\' \ / | » fine';

    const string ARTICLE_QUALITY_TEST_OUTPUT_TITLE =
        '🧪 Come svolgere test automatici su TurboLab.it (verifica dell\'impianto &amp; "collaudo") | @ &amp; ' .
        'òàùèéì # § |!"£$%&amp;/()=?^ &lt; &gt; "double-quoted" \'single quoted\' \ / | » fine';

    protected static ?KernelBrowser $client = null;
    protected static ?Crawler $crawler;

    private array $arrLoginKeyIds = [];


    #[\Override]
    protected function tearDown() : void
    {
        $this->deleteLoginKeys();
        self::ensureKernelShutdown();
        static::$crawler = null;
    }


    //<editor-fold defaultstate="collapsed" desc="*** 👷🏻‍♂️ Services ***">
    protected static function getService(string $name) : ?object
    {
        // boots the kernel and prevents LogicException:
        // Booting the kernel before calling "WebTestCase::createClient()" is not supported, the kernel should only be booted once.
        if( empty(static::$client) ) {

            static::$client = static::createClient();
            static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
            static::$client->setServerParameter('HTTPS', 'https');
        }

        $container = static::getContainer();
        return $container->get($name);
    }


    protected static function getEntityManager() : EntityManagerInterface { return static::getService('doctrine.orm.entity_manager'); }

    protected static function getFactory() : Factory { return static::getService(Factory::class); }


    protected static function loginAsSystem() : void { static::loginAs(User::ID_SYSTEM); }


    /** for the service layer only: a page is opened as somebody with loginBrowserAs() */
    protected static function loginAs(int $userId) : void
    {
        self::createFreshClient();

        $userEntity = static::getEntityManager()->find(UserEntity::class, $userId);
        static::$client->loginUser($userEntity, 'tli_phpbb_cookies');
    }


    // Force a freshly-booted kernel: between tests, tearDown() shuts the kernel down while
    // static::$client retains a stale reference, and loginUser() would throw on getContainer().
    private static function createFreshClient() : void
    {
        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');
    }

    protected static function getMailer() : Mailer { return static::getService(Mailer::class); }

    protected static function getTwig() : Environment { return static::getService(Environment::class); }


    protected static function getArticle(int $articleId = Article::ID_QUALITY_TEST) : Article
    {
        return static::getFactory()->createArticle()->load($articleId);
    }


    protected static function getArticleEditor(int $articleId = Article::ID_QUALITY_TEST) : ArticleEditor
    {
        return static::getFactory()->createArticleEditor()->load($articleId);
    }


    protected static function getArticleCollection() : ArticleCollection
    {
        return static::getFactory()->createArticleCollection();
    }


    // ID_QUALITY_TEST has its ads off (show_ads = 0, kept from TLI1): the ads are checked on the newest article with ads
    protected static function getArticleWithAds() : Article
    {
        foreach(static::getArticleCollection()->loadLatestPublished() as $article) {

            if( $article->showAds() ) {
                return $article;
            }
        }

        static::fail("No published article with ads among the latest ones");
    }


    protected static function getTag(int $tagId = Tag::ID_DEFAULT_TAG) : Tag
    {
        return static::getFactory()->createTag()->load($tagId);
    }


    protected static function getTagCollection() : TagCollection
    {
        return static::getFactory()->createTagCollection();
    }


    protected static function getUser(int $userId = User::ID_TESTER) : User
    {
        return static::getFactory()->createUser()->load($userId);
    }


    protected static function getFile(int $fileId = File::ID_LOGO) : File
    {
        return static::getFactory()->createFile()->load($fileId);
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🔑 A page as a given user ***">
    /**
     * A fresh browser logged in as $userId: static::$client->request() then opens a page, or calls an endpoint, as them.
     * browse() doesn't, nor does whatever calls it (fetchHtml(), fetchDomNode()...): it restarts the client, which
     * drops the cookies
     */
    protected function loginBrowserAs(int $userId) : void
    {
        self::createFreshClient();
        $this->setLoginCookies($userId);
    }


    /**
     * The cookies of a phpBB "remember me" login, for the current client: the stateless firewall reads the user from
     * them at each request (docs/users.md). The key is a real one, in phpBB's table until tearDown(); the "sid" must be
     * there, but its value is never looked up
     */
    protected function setLoginCookies(int $userId) : void
    {
        $rawKey                 = bin2hex(random_bytes(16));
        $this->arrLoginKeyIds[] = md5($rawKey);

        static::getEntityManager()->getConnection()->executeStatement("
            INSERT INTO " . self::getForumTableName('sessions_keys') . " (key_id, user_id, last_ip, last_login)
            VALUES (?, ?, '127.0.0.1', UNIX_TIMESTAMP())
        ", [md5($rawKey), $userId]);

        $cookieJar = static::$client->getCookieJar();
        foreach(['u' => (string)$userId, 'k' => $rawKey, 'sid' => md5($rawKey)] as $name => $value) {
            $cookieJar->set( new Cookie(phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB . $name, $value) );
        }
    }


    private function deleteLoginKeys() : void
    {
        if( empty($this->arrLoginKeyIds) ) {
            return;
        }

        static::getEntityManager()->getConnection()->executeStatement(
            "DELETE FROM " . self::getForumTableName('sessions_keys') . " WHERE key_id IN (?)",
            [$this->arrLoginKeyIds], [ArrayParameterType::STRING]
        );

        $this->arrLoginKeyIds = [];
    }


    /** a member of the staff who is no administrator, from the copy of the forum */
    protected function findEditorId() : int { return $this->findUserIdByStaffMembership(true); }

    /** a plain registered user, no staff, other than the tester: the author of nothing the tests create */
    protected function findRegisteredUserId() : int { return $this->findUserIdByStaffMembership(false); }


    // the groups of App\Entity\PhpBB\User::getRoles(), read as the login reads them
    private function findUserIdByStaffMembership(bool $isEditor) : int
    {
        $memberOf = fn(string $groupNames) => "
            SELECT 1 FROM " . self::getForumTableName('user_group') . " AS user_group
            INNER JOIN " . self::getForumTableName('groups') . " AS `groups` ON `groups`.group_id = user_group.group_id
            WHERE user_group.user_id = users.user_id AND user_group.user_pending = 0 AND `groups`.group_name IN($groupNames)
        ";

        // user_type 0: a normal user, whom the login takes. A founder (3) is an administrator whatever the groups
        $userId =
            static::getEntityManager()->getConnection()->fetchOne("
                SELECT users.user_id FROM " . self::getForumTableName('users') . " AS users
                WHERE
                    users.user_type = 0 AND users.user_id <> ? AND
                    " . ($isEditor ? "" : "NOT ") . "EXISTS(" . $memberOf("'TLI-Staff', 'GLOBAL_MODERATORS'") . ") AND
                    NOT EXISTS(" . $memberOf("'ADMINISTRATORS'") . ")
                ORDER BY users.user_id LIMIT 1
            ", [User::ID_TESTER]);

        if( $userId === false ) {
            $this->markTestSkipped("The forum has no " . ($isEditor ? "editor who is no administrator" : "plain registered user"));
        }

        return (int)$userId;
    }


    private static function getForumTableName(string $table) : string { return $_ENV["APP_FORUM_DB_NAME"] . ".phpbb_$table"; }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 Fixtures ***">
    /**
     * A new article that System authors, for one test to hang its fixtures on (Downloads, images...): the test deletes
     * it in its tearDown(), with deleteFixtureArticle(). Blocked (KO), unlike a draft: no listing shows it but System's
     * own, the search index skips it, and no other test takes it for "the latest draft" (AuthorTest does). An article
     * two test classes share makes them fail at random in the suite: ParaTest runs them at the same time, and one
     * loads the other's fixtures while they are being deleted
     */
    protected static function createFixtureArticle(string $title) : int
    {
        return
            static::getFactory()->createArticleEditor()
                ->setTitle($title)
                ->setFormat(ArticleFormat::ARTICLE)
                ->setPublishingStatus(PublishingStatus::KO)
                ->addAuthor( static::getUser(User::ID_SYSTEM) )
                ->save()->getId();
    }


    /** an article of createFixtureArticle(), with its junctions, if it's still there; in a kernel of its own */
    protected static function deleteFixtureArticle(int $articleId) : void
    {
        static::loginAsSystem();

        $entity = static::getEntityManager()->find(ArticleEntity::class, $articleId);
        if( $entity !== null ) {
            static::getFactory()->createArticleEditor($entity)->delete();
        }
    }


    /**
     * A test's articles, deleted in SQL: those of $arrIds and those whose title starts with $titlePrefix (a run stopped
     * half-way leaves its own), with their junctions (ON DELETE CASCADE) and their search documents, which a DELETE in
     * SQL leaves behind. Found with a plain SELECT, which locks nothing, then deleted by ID: a DELETE … WHERE title LIKE
     * locks a range of the title index, past the fixtures, and InnoDB rolled back the open transaction of a class
     * running at the same time (TagReplacementTest) to break the deadlock
     */
    protected static function deleteTestArticles(string $titlePrefix, array $arrIds = []) : void
    {
        $entityManager  = static::getEntityManager();
        $connection     = $entityManager->getConnection();

        $arrFound   = $connection->fetchFirstColumn("SELECT id FROM article WHERE title LIKE ?", [$titlePrefix . '%']);
        $arrIds     = array_values( array_unique( array_map(intval(...), [...$arrIds, ...$arrFound]) ) );
        if( empty($arrIds) ) {
            return;
        }

        static::unindexArticles( $entityManager->getRepository(ArticleEntity::class)->findBy(['id' => $arrIds]) );
        $connection->executeStatement("DELETE FROM article WHERE id IN (?)", [$arrIds], [ArrayParameterType::INTEGER]);
    }


    /**
     * The search documents of a test's articles: the index takes an article at each save, outside the database, so
     * neither a rollback nor a DELETE in SQL removes it. An entity no save reached (no ID) has none
     */
    protected static function unindexArticles(array $arrEntities) : void
    {
        $arrSaved = array_values( array_filter($arrEntities, fn(ArticleEntity $entity) => $entity->getId() !== null) );
        if( !empty($arrSaved) ) {
            static::getService(SearchManagerInterface::class)->remove($arrSaved);
        }
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🕸️ Crawler ***">
    protected function fetchHtml(string $url, string $method = Request::METHOD_GET, bool $toLower = true) : string
    {
        $this->browse($url, $method);
        $this->assertResponseIsSuccessful("Failing URL: " . $url);

        $html = static::$client->getResponse()->getContent();
        $this->assertNotEmpty($html, "Failing URL: " . $url);

        if($toLower) {
            $html = mb_strtolower($html);
        }

        return $html;
    }


    protected function fetchImage(string $url, string $contentType = 'image/avif') : string
    {
        // WebTestCase doesn't support fetching static files from /public/ and just returns 404
        // https://stackoverflow.com/a/41518169
        if( stripos($url, '/images/') !== false ) {

            $siteUrl    = trim('https://' . $_ENV["APP_SITE_DOMAIN"], '/');
            $filePath   = getcwd() . '/public' . str_ireplace($siteUrl, '', $url);
            $this->assertFileExists($filePath);
            return file_get_contents($filePath);
        }

        $image = $this->fetchHtml($url, Request::METHOD_GET, false);
        if( !empty($contentType) ) {
            $this->assertResponseHeaderSame('content-type', $contentType);
        }

        return $image;
    }


    public function fetchFormByName(string $url, string $formName) : Form
    {
        return $this->fetchForm($url, "[name=" . $formName . "]");
    }


    public function fetchForm(string $url, string $formSelector) : Form
    {
        $crawler = $this->browse($url);
        $this->assertResponseIsSuccessful("Failure before extracting form from $url");
        return $crawler->filter("form" . $formSelector)->form();
    }


    public function browse(string $url, string $method = 'GET') : Crawler
    {
        // prevent "Kernel has already been booted"
        if( empty(static::$client) ) {

            // a data provider (or a test that reset static::$client) may have left a booted kernel behind
            static::ensureKernelShutdown();
            static::$client = static::createClient();
            static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
            static::$client->setServerParameter('HTTPS', 'https');

            // prevent add the path twice on second call
        } else {

            static::$client->restart();
        }

        static::$crawler = static::$client->request($method, $url);
        return static::$crawler;
    }


    public function fetchDomNode(string $url, string $selector = "html") : Crawler
    {
        $crawler = $this->browse($url);
        $this->assertResponseIsSuccessful("Failing URL: " . $url);
        return $crawler->filter($selector);
    }


    public function expectRedirect(string $urlFirst, string $expectedUrlRedirectTo, int $expectedHttpStatus = Response::HTTP_MOVED_PERMANENTLY) : void
    {
        $this->browse($urlFirst);
        $this->assertResponseRedirects(
            $expectedUrlRedirectTo, $expectedHttpStatus,
            'Redirect failed! URL: ##' . $urlFirst . '## doesn\'t redirect to ##' . $expectedUrlRedirectTo . "##"
        );
    }


    public function expect404(string $url) : static
    {
        $this->browse($url);
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND,
            'Expected 404 check failed! URL: ##' . $url . '## doesn\'t return ' . Response::HTTP_NOT_FOUND
        );

        return $this;
    }


    /**
     * Every style of a page, in its order (the cascade's): the stylesheets it links from the build, read from disk, and
     * its inline <style>s. A stylesheet from elsewhere is left out
     */
    protected function fetchStyles(string $url) : string
    {
        $arrStyles =
            $this->fetchDomNode($url)->filter('head link[rel="stylesheet"], head style')->each(function(Crawler $node) : string {

                if( $node->nodeName() === 'style' ) {
                    return $node->text(null, false);
                }

                $path = (string)parse_url((string)$node->attr('href'), PHP_URL_PATH);
                if( !str_starts_with($path, '/build/') ) {
                    return '';
                }

                $filePath = (string)static::getProjectFilePath("public$path");
                $this->assertFileExists($filePath, "The page links a stylesheet the build doesn't have");
                return (string)file_get_contents($filePath);
            });

        return implode(PHP_EOL, $arrStyles);
    }


    /**
     * What makes the ads on a page, counted part by part for the tests on who gets them (hasAds). Elements, not
     * strings: a page's styles name .tli-handstop too
     */
    protected function countAdParts(Crawler $page) : array
    {
        return [
            'Clickio scripts (header code, consent tool, stickies)' => $page->filter('script[src*="clickio"]')->count(),
            'Clickio ad units'                                      => $page->filter('script.__lxGc__')->count(),
            'ad-blocker warnings'                                   => $page->filter('.tli-handstop')->count(),
            'the "ads expected" flag for economics.js'              => substr_count($page->html(), 'tliExpectAxx'),
        ];
    }
    //</editor-fold>


    protected function generateUrl(string $name = 'app_home', array $arrUrlParams = [], int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        return static::getService('router.default')->generate($name, $arrUrlParams, $urlType);
    }


    protected static function getProjectFilePath(string $relativeFilePath) : ?string
    {
        return static::getService(ProjectDir::class)->getProjectDirFromFile($relativeFilePath);
    }


    protected static function getTestAssetContent(string $filename) : ?string
    {
        $assetFilePath = "assets/test/$filename";
        $path = static::getProjectFilePath($assetFilePath);
        return file_get_contents($path);
    }


    protected function listingChecker(array $arrUrlsToTest, array $arrExpectedStrings) : array
    {
        foreach($arrUrlsToTest as $url) {

            $html = $this->fetchHtml($url);

            foreach($arrExpectedStrings as $expectedString) {

                $expectedString = mb_strtolower($expectedString);
                $this->assertStringContainsString($expectedString, $html, "Failing URL: $url");
            }
        }

        return $arrUrlsToTest;
    }


    protected function internalLinksChecker(Crawler $crawler) : static
    {
        $aNodes = $crawler->filter('a');
        $arrCheckedHrefs = [];
        foreach($aNodes->extract(['href']) as $href) {

            if( empty($href) || empty(trim($href)) ) {
                continue;
            }

            // listing pages link the same URL many times (title, image, "read more"...): check each one once
            if( array_key_exists($href, $arrCheckedHrefs) ) {
                continue;
            }

            $arrCheckedHrefs[$href] = true;

            // local file: Windows Bootable DVD Generator
            if(
                static::getService(FileUrlGenerator::class)->isUrl($href) &&
                str_ends_with($href, "/scarica/1")
            ) {
                $file = $this->fetchHtml($href, Request::METHOD_GET, false);
                $this->assertNotEmpty($file);
                $this->assertResponseHeaderSame('content-type', 'application/zip');

                // local file: Estensioni video HEVC (appx 64 bit)
            } else if(
                static::getService(FileUrlGenerator::class)->isUrl($href) &&
                str_ends_with($href, "/scarica/400")
            ) {
                $file = $this->fetchHtml($href, Request::METHOD_GET, false);
                $this->assertNotEmpty($file);
                $this->assertResponseHeaderSame('content-type', 'application/zip');

                // local file: Batch configurazione macOS in VirtualBox
            } else if(
                static::getService(FileUrlGenerator::class)->isUrl($href) &&
                str_ends_with($href, "/scarica/362")
            ) {
                $file = $this->fetchHtml($href, Request::METHOD_GET, false);
                $this->assertNotEmpty($file);
                $this->assertResponseHeaderSame('content-type', 'text/x-msdos-batch; charset=UTF-8');

                // remote file (must redirect... somewhere)
            } else if( static::getService(FileUrlGenerator::class)->isUrl($href) ) {

                $this->browse($href);
                $this->assertResponseRedirects();

                // author
            } elseif( stripos($href, "/utenti/") !== false ) {

                $this->browse($href);
                $this->assertResponseIsSuccessful();

                // article
            } elseif( static::getService(ArticleUrlGenerator::class)->isUrl($href) ) {

                $articleUrlGenerator    = static::getFactory()->getArticleUrlGenerator();
                $articleId              = $articleUrlGenerator->extractIdFromUrl($href);
                $shortUrlPath           = $articleUrlGenerator->generateShortUrlFromId($articleId, UrlGeneratorInterface::ABSOLUTE_PATH);

                // short URL (/1939): a permanent redirect to the canonical URL, which must then load
                if( parse_url($href, PHP_URL_PATH) == $shortUrlPath ) {

                    $this->browse($href);
                    $this->assertResponseRedirects(
                        static::getArticle($articleId)->getUrl(), Response::HTTP_MOVED_PERMANENTLY, "Failing URL: " . $href
                    );

                    $href = static::$client->getResponse()->headers->get('Location');
                }

                $this->fetchHtml($href);

                // tag
            } elseif( static::getService(TagUrlGenerator::class)->isUrl($href) ) {

                $this->fetchHtml($href);
            }
        }

        return $this;
    }


    protected function internalImagesChecker(Crawler $crawler) : static
    {
        $imgNodes = $crawler->filter('img');
        foreach($imgNodes->extract(['src']) as $src) {

            $this->assertNotEmpty($src);

            $siteUrl = trim('https://' . $_ENV["APP_SITE_DOMAIN"], '/');
            if( !str_starts_with($src, '/') && !str_starts_with($src, $siteUrl) ) {
                // testing external images, such as YouTube thumbnails, is not supported
                continue;
            }

            if( str_starts_with($src, '/forum/') || str_starts_with($src, "{$siteUrl}forum/") ) {
                // testing forum images is not supported
                continue;
            }

            if( str_ends_with($src, '/immagini/reg/6/image-26662.avif') ) {
                // deleted image in quality test article
                $this->expect404($src);
                continue;
            }

            // the served format follows the URL extension (eg: newsletter spotlights use PNG via getMetaUrl())
            $urlExtension = strtolower( (string)pathinfo((string)parse_url($src, PHP_URL_PATH), PATHINFO_EXTENSION) );
            $expectedContentType = match($urlExtension) {
                'jpg', 'jpeg'   => 'image/jpeg',
                ''              => 'image/avif',
                default         => "image/$urlExtension",
            };

            $this->fetchImage($src, $expectedContentType);
        }

        return $this;
    }


    protected static function calculateExpectedTotalPages(int $totalItemsBeforePagination) : int
    {
        // mirrors TurboLabIt\PaginatorBundle\Service\Paginator::buildByTotalItems()
        $itemsPerPage   = static::getService(Paginator::class)->getItemsPerPageNum();
        $totalPages     = (int)ceil($totalItemsBeforePagination / $itemsPerPage);
        return max(1, $totalPages);
    }


    protected function internalPaginatorChecker(string $url, ?int $expectedTotalPageNum) : static
    {
        // first page
        $crawler        = $this->fetchDomNode($url, 'body');
        $paginator      = $crawler->filter('ul.pagination');

        // "go to the beginning" and "go to the previous page" must be disabled on the first page
        foreach(['tli-pagination-first', 'tli-pagination-prev'] as $class) {

            $li = $paginator->filter('.' . $class);
            $this->assertTrue(
                $li->attr('class') !== null &&
                in_array('disabled', explode(' ', $li->attr('class')))
            );

            $link = $li->filter('a')->getNode(0);
            $this->assertEmpty($link);
        }


        // "go to the next page" and "go to the last page" must be available
        foreach(['tli-pagination-next', 'tli-pagination-last'] as $class) {

            $li = $paginator->filter('.' . $class);
            $this->assertTrue(
                $li->attr('class') !== null &&
                !in_array('disabled', explode(' ', $li->attr('class')))
            );

            $link = $li->filter('a');
            $this->assertNotEmpty( $link->getNode(0) );

            if( $class !== 'tli-pagination-next' ) {
                continue;
            }

            $nextHref = $link->attr('href');
            $this->assertStringEndsWith('/2', $nextHref);
        }


        // loop on every page but first and last
        for($i = 2; $i < $expectedTotalPageNum; $i++) {

            // URL of the current page. It will be checked against "prev" on the next page
            $nextPagePrevLinkUrl = $url;

            // this is the URL of the page to request and test now
            $url = $nextHref;

            $crawler    = $this->fetchDomNode($url, 'body');
            $paginator  = $crawler->filter('ul.pagination');

            // "go to the beginning" and "go to the previous page" must be available on the 2nd+ page
            foreach(['tli-pagination-first', 'tli-pagination-prev'] as $class) {

                $li = $paginator->filter('.' . $class);
                $this->assertTrue(
                    $li->attr('class') !== null &&
                    !in_array('disabled', explode(' ', $li->attr('class')))
                );

                $link = $li->filter('a');
                $this->assertNotEmpty( $link->getNode(0) );

                if( $class !== 'tli-pagination-prev' ) {
                    continue;
                }

                $prevHref = $link->attr('href');
                $this->assertEquals($nextPagePrevLinkUrl, $prevHref);
            }


            // "go to the next page" and "go to the last page" must be available
            foreach(['tli-pagination-next', 'tli-pagination-last'] as $class) {

                $li = $paginator->filter('.' . $class);
                $this->assertTrue(
                    $li->attr('class') !== null &&
                    !in_array('disabled', explode(' ', $li->attr('class')))
                );

                $link = $li->filter('a');
                $this->assertNotEmpty( $link->getNode(0) );

                if( $class !== 'tli-pagination-next' ) {
                    continue;
                }

                $nextHref = $link->attr('href');
                $this->assertStringEndsWith('/' . $i + 1, $nextHref);
            }
        }


        // last page
        $lastPageUrl = $nextHref;

        // URL of the current page. It will be checked against "prev" on the next page
        $nextPagePrevLinkUrl = $url;

        $crawler = $this->fetchDomNode($lastPageUrl, 'body');
        $paginator = $crawler->filter('ul.pagination');

        // "go to the beginning" and "go to the previous page" must be available on the last page
        foreach(['tli-pagination-first', 'tli-pagination-prev'] as $class) {

            $li = $paginator->filter('.' . $class);
            $this->assertTrue(
                $li->attr('class') !== null &&
                !in_array('disabled', explode(' ', $li->attr('class')))
            );

            $link = $li->filter('a');
            $this->assertNotEmpty( $link->getNode(0) );

            if( $class !== 'tli-pagination-prev' ) {
                continue;
            }

            $prevHref = $link->attr('href');
            $this->assertEquals($nextPagePrevLinkUrl, $prevHref);
        }

        // "go to the next page" and "go to the last page" must be disabled on the first page
        foreach(['tli-pagination-next', 'tli-pagination-last'] as $class) {

            $li = $paginator->filter('.' . $class);
            $this->assertTrue(
                $li->attr('class') !== null &&
                in_array('disabled', explode(' ', $li->attr('class')))
            );

            $link = $li->filter('a')->getNode(0);
            $this->assertEmpty($link);
        }

        // requesting an over-limit page must redirect to the last page
        $basePageUrl = substr($lastPageUrl, 0, strrpos($lastPageUrl, "/")) . "/";
        foreach([1, 2, 3, 50, 99, 175, 7948] as $lastPageMultiplier)
        {
            $overlimitPageNum =
                $lastPageMultiplier < 5
                    ? ( $expectedTotalPageNum + $lastPageMultiplier )
                    : ( $expectedTotalPageNum * $lastPageMultiplier );


            $overlimitUrl = $basePageUrl . $overlimitPageNum;
            $this->expectRedirect($overlimitUrl, $lastPageUrl, Response::HTTP_FOUND);
        }

        return $this;
    }


    protected static function repackDataProviderArray(array $arrInput) : array
    {
        $arrRepacked = [];
        foreach($arrInput as $key => $item) {
            $arrRepacked[$key] = [$item];
        }

        return $arrRepacked;
    }


    protected function assertNoLegacyEntities(string $text) : void
    {
        $arrEntities = $this->getService(HtmlProcessorForDisplay::class)->getLegacyEntities();

        $escapedEntities = array_map(fn($entity) => preg_quote($entity, '/'), $arrEntities );

        $pattern = '/' . implode('|', $escapedEntities) . '/';

        $this->assertDoesNotMatchRegularExpression($pattern, $text);
    }


    protected function assertNoEntities(string $text) : void
    {
        $arrEntities = get_html_translation_table(HTML_ENTITIES);

        $escapedEntities = array_map(fn($entity) => preg_quote($entity, '/'), $arrEntities );

        $pattern = '/' . implode('|', $escapedEntities) . '/';

        $this->assertDoesNotMatchRegularExpression($pattern, $text);
    }


    protected function encodeQuotes(string $htmlFromCrawler) : string
    {
        // workaround for: the quotes are decoded automatically by the crawler
        $arrQuoteEncodeMap = [
            '"' => '&quot;',
            "'" => '&apos;'
        ];

        return str_ireplace(array_keys($arrQuoteEncodeMap), $arrQuoteEncodeMap, $htmlFromCrawler);
    }


    protected function assertSameUrlWithoutDomain(string $expectedUrl, string $actualUrl, ?string $errorMessage = '') : void
    {
        foreach([&$expectedUrl, &$actualUrl] as &$url) {
            $url = ltrim($url, 'https://' . $_ENV["APP_SITE_DOMAIN"]);
        }

        $this->assertSame($expectedUrl, $actualUrl, $errorMessage);
    }
}
