<?php
namespace App\Tests\Editor;

use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Security\phpBBCookiesAuthenticator;
use App\Service\Cms\Article;
use App\Service\Cms\Badge;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


/**
 * The editor's format, "Uso AI" and publishing-status menus, the administrators' publishing date picker, the
 * calendar's articles they drag to another day and the save, through HTTP as their JavaScript calls them (format.js,
 * ai-badge.js, publishing-status.js, article-edit-publishable.js, calendar.js, article-edit-contenteditable.js): the
 * choices the status menu gets with the article page, who gets the picker and who may move the calendar's articles, what
 * a change answers (StatusBar shows the message, ArticleMeta.update() reads the rest of the JSON), and the refusals: 403
 * for what the user may not do, 400 for a request the menus never send, 412 for a save that would wipe out an edit made
 * elsewhere, which the open page also looks for (article-edit-freshness.js). The planner and the Sentinel behind them have their own tests (ArticlePlannerTest,
 * CommentsTopicModerationBypassTest...).
 *
 * The article is a draft of the tester, a plain registered user, created for each test and deleted after it; the
 * picker's is published, saved so without the planner, in 2006: no list of the latest articles shows it. Nothing here
 * publishes: no e-mail goes out, no comments topic is opened. Logged in through forged phpBB cookies, as in
 * StaffNoAdsTest: a KernelBrowser login doesn't reach the stateless firewall
 */
class ArticleEditorMenusTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX       = 'tli-test-editor-menus-';
    private const string FAKE_PHPBB_RAW_KEY_PREFIX  = 'tli-test-editor-menus-';

    // what ArticleMeta.update() reads, besides the "message" of the status bar
    private const array JSON_KEYS = ['message', 'path', 'title', 'strip', 'views', 'commentsNum', 'files', 'tags', 'bios', 'badges'];

    // the published article's date: its seconds are kept by a save that doesn't change the minute
    private const string PUBLISHED_AT = '2006-05-04 03:02:01';

    private array $arrArticleIds    = [];
    private array $arrForgedUserIds = [];


    public static function statusMenuProvider() : array
    {
        return [
            // a founder: every status, and the urgent publication
            'admin'     => [User::ID_DEFAULT_ADMIN, [0, 3, 5, 7, Article::PUBLISHING_ACTION_PUBLISH_URGENTLY]],
            // the article's author: draft, ready
            'author'    => [User::ID_TESTER, [0, 3]]
        ];
    }


    #[DataProvider('statusMenuProvider')]
    public function testTheStatusMenuOffersWhatTheSentinelAllows(int $userId, array $arrExpectedStatuses) : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies($userId);

        $url = static::getFactory()->createArticle()->load($articleId)->getUrl();
        static::$client->request('GET', $url);
        $html = (string)static::$client->getResponse()->getContent();

        // a draft answers 503, and shows the editor to whoever may edit it
        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, static::$client->getResponse()->getStatusCode());

        $this->assertMatchesRegularExpression(
            '/window\.TLI_EDITOR_AVAILABLE_PUBLISHING_STATUSES = (\[[0-9,]*\]);/', $html,
            "The status menu's choices are not on the page of user $userId: not logged in, or not the editor"
        );

        preg_match('/window\.TLI_EDITOR_AVAILABLE_PUBLISHING_STATUSES = (\[[0-9,]*\]);/', $html, $arrMatches);
        $this->assertSame($arrExpectedStatuses, json_decode($arrMatches[1], true, 2, JSON_THROW_ON_ERROR));
    }


    public function testTheAuthorChangesTheFormat() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        $json = $this->postOk( $this->changeFormatUrl($articleId, ArticleFormat::NEWS->value) );
        $this->assertStringStartsWith("✅ OK! Formato editoriale modificato correttamente.", $json['message']);
        $this->assertSame(ArticleFormat::NEWS->value, $this->storedValue($articleId, 'format'));

        $json = $this->postOk( $this->changeFormatUrl($articleId, ArticleFormat::NEWS->value) );
        $this->assertStringStartsWith(
            "✅ OK! Il formato editoriale è già quello desiderato. Nessuna modifica necessaria", $json['message']
        );
    }


    public static function noFormatProvider() : array { return [[0], [7], [9]]; }


    #[DataProvider('noFormatProvider')]
    public function testANumberThatIsNoFormatIsTheClientsMistake(int $format) : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        static::$client->request('POST', $this->changeFormatUrl($articleId, $format));

        $this->assertTextResponse(Response::HTTP_BAD_REQUEST, "🚨 Invalid format for the article");
        $this->assertSame(ArticleFormat::ARTICLE->value, $this->storedValue($articleId, 'format'));
    }


    public function testTheAuthorSetsAndRemovesTheAiBadge() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        $this->assertTheAiMenuAndTheBadgeOnThePage($articleId, false);

        $json = $this->postOk( $this->setAiBadgeUrl($articleId), ['aiBadge' => '1'] );
        $this->assertStringStartsWith("✅ OK! Uso AI: \"sì\". Badge AI aggiunto all'articolo", $json['message']);
        // stored with who set it
        $this->assertSame([User::ID_TESTER], $this->storedAiBadgeUserIds($articleId));
        // ArticleMeta.update() shows it above the text
        $this->assertCount(1, new Crawler($json['badges'])->filter('#tli-badge-' . Badge::ID_AI . '-text'));

        $json = $this->postOk( $this->setAiBadgeUrl($articleId), ['aiBadge' => '1'] );
        $this->assertStringStartsWith("✅ OK! Uso AI era già \"sì\". Nessuna modifica necessaria", $json['message']);
        $this->assertSame([User::ID_TESTER], $this->storedAiBadgeUserIds($articleId));

        $this->assertTheAiMenuAndTheBadgeOnThePage($articleId, true);

        $json = $this->postOk( $this->setAiBadgeUrl($articleId), ['aiBadge' => '0'] );
        $this->assertStringStartsWith("✅ OK! Uso AI: \"no\". Badge AI rimosso dall'articolo", $json['message']);
        $this->assertSame([], $this->storedAiBadgeUserIds($articleId));
        $this->assertCount(0, new Crawler($json['badges'])->filter('.tli-badge'));

        $json = $this->postOk( $this->setAiBadgeUrl($articleId), ['aiBadge' => '0'] );
        $this->assertStringStartsWith("✅ OK! Uso AI era già \"no\". Nessuna modifica necessaria", $json['message']);

        $this->assertTheAiMenuAndTheBadgeOnThePage($articleId, false);
    }


    public function testTheStaffSetsTheAiBadgeOnAnyArticle() : void
    {
        $articleId  = $this->createDraftOfTheTester();
        $editorId   = $this->findUserWhoIsNoAdministrator('editor');
        $this->loginWithForgedPhpBBCookies($editorId);

        $this->postOk( $this->setAiBadgeUrl($articleId), ['aiBadge' => '1'] );
        $this->assertSame([$editorId], $this->storedAiBadgeUserIds($articleId));
    }


    public function testWhoMayNotEditTheArticleGetsNoAiMenu() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies( $this->findRegisteredUserWhoIsNoAuthor() );

        static::$client->request('POST', $this->setAiBadgeUrl($articleId), ['aiBadge' => '1']);

        $this->assertTextResponse(Response::HTTP_FORBIDDEN, "🚨 Non hai i permessi per modificare questo articolo");
        $this->assertSame([], $this->storedAiBadgeUserIds($articleId));
    }


    public static function noAiChoiceProvider() : array
    {
        return [
            'another number'    => [['aiBadge' => '2']],
            'a word'            => [['aiBadge' => 'true']],
            'a padded one'      => [['aiBadge' => '01']],
            'empty'             => [['aiBadge' => '']],
            'missing'           => [[]]
        ];
    }


    #[DataProvider('noAiChoiceProvider')]
    public function testAValueTheAiMenuNeverSendsIsTheClientsMistake(array $arrParameters) : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        static::$client->request('POST', $this->setAiBadgeUrl($articleId), $arrParameters);

        $this->assertTextResponse(Response::HTTP_BAD_REQUEST, "🚨 Valore di \"Uso AI\" non valido.");
        $this->assertSame([], $this->storedAiBadgeUserIds($articleId));
    }


    public function testAListWhereOneAiChoiceIsDueIsTheClientsMistake() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        static::$client->request('POST', $this->setAiBadgeUrl($articleId), ['aiBadge' => ['1']]);

        $this->assertSame(Response::HTTP_BAD_REQUEST, static::$client->getResponse()->getStatusCode());
        $this->assertSame([], $this->storedAiBadgeUserIds($articleId));
    }


    public static function settableStatusProvider() : array
    {
        return [
            // the "ready" link and the menu of an author: ready for review
            'author, ready'     => [User::ID_TESTER, PublishingStatus::READY_FOR_REVIEW->value],
            // an admin blocks it
            'admin, blocked'    => [User::ID_DEFAULT_ADMIN, PublishingStatus::KO->value]
        ];
    }


    #[DataProvider('settableStatusProvider')]
    public function testTheMenuSetsAStatus(int $userId, int $status) : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies($userId);

        $json = $this->postOk( $this->setPublishingStatusUrl($articleId), ['status' => $status] );
        $this->assertStringStartsWith("✅ OK! Stato di pubblicazione modificato correttamente", $json['message']);
        $this->assertSame($status, $this->storedValue($articleId, 'publishing_status'));
    }


    public static function statusNotOfferedProvider() : array
    {
        return [
            'admin, no status'          => [User::ID_DEFAULT_ADMIN, 9],
            'author, publish'           => [User::ID_TESTER, PublishingStatus::PUBLISHED->value],
            'author, block'             => [User::ID_TESTER, PublishingStatus::KO->value],
            'author, publish urgently'  => [User::ID_TESTER, Article::PUBLISHING_ACTION_PUBLISH_URGENTLY]
        ];
    }


    #[DataProvider('statusNotOfferedProvider')]
    public function testAStatusTheMenuDoesNotOfferIsForbidden(int $userId, int $status) : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies($userId);

        static::$client->request('POST', $this->setPublishingStatusUrl($articleId), ['status' => $status]);

        $this->assertTextResponse(Response::HTTP_FORBIDDEN, "🚨 Non hai i permessi per impostare questo stato di pubblicazione");
        $this->assertSame(PublishingStatus::DRAFT->value, $this->storedValue($articleId, 'publishing_status'));
    }


    public static function noStatusProvider() : array
    {
        return [
            'a word'    => [['status' => 'abc']],
            'empty'     => [['status' => '']],
            'missing'   => [[]]
        ];
    }


    #[DataProvider('noStatusProvider')]
    public function testAStatusThatIsNoNumberIsTheClientsMistake(array $arrParameters) : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        static::$client->request('POST', $this->setPublishingStatusUrl($articleId), $arrParameters);

        $this->assertTextResponse(Response::HTTP_BAD_REQUEST, "🚨 Stato di pubblicazione non valido.");
        $this->assertSame(PublishingStatus::DRAFT->value, $this->storedValue($articleId, 'publishing_status'));
    }


    public function testAListWhereOneStatusIsDueIsTheClientsMistake() : void
    {
        // status[]=3: Symfony refuses to read a list as one value (a BadRequestException, a RequestExceptionInterface)
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        static::$client->request('POST', $this->setPublishingStatusUrl($articleId), ['status' => [PublishingStatus::READY_FOR_REVIEW->value]]);

        $this->assertSame(Response::HTTP_BAD_REQUEST, static::$client->getResponse()->getStatusCode());
        $this->assertSame(PublishingStatus::DRAFT->value, $this->storedValue($articleId, 'publishing_status'));
    }


    public function testWithoutLoginTheMenusAreForbiddenWhateverTheyAsk() : void
    {
        $articleId          = $this->createDraftOfTheTester();
        $publishedArticleId = $this->createPublishedArticleOfTheTester();

        // a fresh browser, no phpBB cookies: the login comes first, before the value is even read
        static::ensureKernelShutdown();
        static::$client = static::createClient();

        foreach([
            [$this->changeFormatUrl($articleId, ArticleFormat::NEWS->value), []],
            [$this->changeFormatUrl($articleId, 9), []],
            [$this->setAiBadgeUrl($articleId), ['aiBadge' => '1']],
            [$this->setAiBadgeUrl($articleId), ['aiBadge' => 'abc']],
            [$this->setPublishingStatusUrl($articleId), ['status' => PublishingStatus::READY_FOR_REVIEW->value]],
            [$this->setPublishingStatusUrl($articleId), ['status' => 'abc']],
            [$this->setPublishedAtUrl($publishedArticleId), ['publishedAt' => '2005-06-07T08:09']],
            [$this->setPublishedAtUrl($publishedArticleId), ['publishedAt' => 'abc']]
        ] as [$url, $arrParameters]) {

            static::$client->request('POST', $url, $arrParameters);
            $this->assertTextResponse(Response::HTTP_FORBIDDEN, "🚨 Per accedere a questa risorsa devi eseguire login");
        }

        $this->assertSame(ArticleFormat::ARTICLE->value, $this->storedValue($articleId, 'format'));
        $this->assertSame([], $this->storedAiBadgeUserIds($articleId));
        $this->assertSame(PublishingStatus::DRAFT->value, $this->storedValue($articleId, 'publishing_status'));
        $this->assertSame(self::PUBLISHED_AT, $this->storedPublishedAt($publishedArticleId));
    }


    public function testTheAdministratorGetsTheDateThatOpensThePicker() : void
    {
        $articleId = $this->createPublishedArticleOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        $crawler = static::$client->request('GET', static::getFactory()->createArticle()->load($articleId)->getUrl());
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());

        $picker = $crawler->filter('#tli-article-meta-strip .tli-published-at');
        $this->assertCount(1, $picker, "The administrator must get the publishing date picker in the meta strip");

        // the date as everyone sees it, with a pencil: the picker opens on click (article-edit-publishable.js)
        $this->assertSame('04/05/2006, 03:02', $picker->filter('button.tli-published-at-open')->text());
        $this->assertCount(1, $picker->filter('button.tli-published-at-open .fa-pen'));

        $form = $picker->filter('form');
        $this->assertNotNull($form->attr('hidden'), "The picker must stay closed until the date is clicked");
        $this->assertSame($this->setPublishedAtUrl($articleId, UrlGeneratorInterface::ABSOLUTE_PATH), $form->attr('action'));
        $this->assertSame('2006-05-04T03:02', $form->attr('data-value'));
        $this->assertSame('2006-05-04', $form->filter('input[type="date"][name="date"]')->attr('value'));

        // 24 hours, whatever the browser's language, from 08: the night's hours come last
        $this->assertSame(
            array_map(fn(int $hour) => sprintf('%02d', $hour), [...range(8, 23), ...range(0, 7)]),
            $form->filter('select[name="hour"] option')->each(fn(Crawler $option) => $option->attr('value'))
        );
        $this->assertSame('03', $form->filter('select[name="hour"] option[selected]')->attr('value'));

        $this->assertCount(60, $form->filter('select[name="minute"] option'));
        $this->assertSame('02', $form->filter('select[name="minute"] option[selected]')->attr('value'));

        // "Adesso" only fills the picker: a plain button, never a submit
        $this->assertSame('button', $form->filter('button.tli-published-at-now')->attr('type'));

        // "Salva" shows only once the date changes
        $this->assertNotNull( $form->filter('button[type="submit"]')->attr('hidden') );
    }


    public static function noAdministratorProvider() : array
    {
        return [
            // the article's own author, a plain registered user
            'author'    => ['author'],
            // the staff edits every article, but only the administrators date them
            'editor'    => ['editor']
        ];
    }


    #[DataProvider('noAdministratorProvider')]
    public function testWhoIsNoAdministratorGetsTheDateAsText(string $who) : void
    {
        $articleId = $this->createPublishedArticleOfTheTester();
        $this->loginWithForgedPhpBBCookies( $this->findUserWhoIsNoAdministrator($who) );

        $crawler = static::$client->request('GET', static::getFactory()->createArticle()->load($articleId)->getUrl());
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());

        // the editor is there: the picker is missing for who they are, not because they aren't logged in
        $this->assertStringContainsString(
            'window.TLI_EDITOR_AVAILABLE_PUBLISHING_STATUSES', (string)static::$client->getResponse()->getContent()
        );

        $this->assertCount(0, $crawler->filter('.tli-published-at, .tli-published-at-open, input[type="date"]'));
        $this->assertStringContainsString('Pubblicato: 04/05/2006, 03:02', $crawler->filter('#tli-article-meta-strip')->text());
    }


    public function testTheAdministratorSetsTheDate() : void
    {
        $articleId = $this->createPublishedArticleOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        $json = $this->postOk( $this->setPublishedAtUrl($articleId), ['publishedAt' => '2005-06-07T08:09'] );
        $this->assertStringStartsWith("✅ OK! Data di pubblicazione modificata: 07/06/2005 08:09", $json['message']);

        $this->assertSame('2005-06-07 08:09:00', $this->storedPublishedAt($articleId));
        $this->assertSame(PublishingStatus::PUBLISHED->value, $this->storedValue($articleId, 'publishing_status'));

        // ArticleMeta.update() puts the strip back with the new date in the picker
        $this->assertStringContainsString('data-value="2005-06-07T08:09"', $json['strip']);
    }


    public function testTheSameMinuteKeepsTheStoredSeconds() : void
    {
        $articleId = $this->createPublishedArticleOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        $json = $this->postOk( $this->setPublishedAtUrl($articleId), ['publishedAt' => '2006-05-04T03:02'] );
        $this->assertStringStartsWith(
            "✅ OK! La data di pubblicazione è già quella desiderata. Nessuna modifica necessaria", $json['message']
        );

        $this->assertSame(self::PUBLISHED_AT, $this->storedPublishedAt($articleId));
    }


    #[DataProvider('noAdministratorProvider')]
    public function testWhoIsNoAdministratorMayNotSetTheDate(string $who) : void
    {
        $articleId = $this->createPublishedArticleOfTheTester();
        $this->loginWithForgedPhpBBCookies( $this->findUserWhoIsNoAdministrator($who) );

        static::$client->request('POST', $this->setPublishedAtUrl($articleId), ['publishedAt' => '2005-06-07T08:09']);

        $this->assertTextResponse(Response::HTTP_FORBIDDEN, "🚨 Non hai i permessi per modificare la data di pubblicazione di questo articolo");
        $this->assertSame(self::PUBLISHED_AT, $this->storedPublishedAt($articleId));
    }


    public function testTheAdministratorMovesAnArticleOnTheCalendar() : void
    {
        $articleId = $this->createPublishedArticleOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        $calendar = static::$client->request('GET', $this->generateUrl('app_calendar'))->filter('#calendar');
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());

        // the address calendar.js calls: the page's, with the ID of the event in
        $event  = $this->findInTheCalendar($articleId, '2006-05-01', '2006-05-31');
        $url    = str_replace('{id}', (string)$event['id'], (string)$calendar->attr('data-set-published-at-url'));
        $this->assertSame($this->setPublishedAtUrl($articleId, UrlGeneratorInterface::ABSOLUTE_PATH), $url);

        // dropped on another day, with the time it had
        $this->assertSame('2006-05-04 03:02', $event['start']);
        $this->postOk($url, ['publishedAt' => '2006-05-20T03:02']);

        $this->assertSame('2006-05-20 03:02:00', $this->storedPublishedAt($articleId));
        $this->assertSame('2006-05-20 03:02', $this->findInTheCalendar($articleId, '2006-05-01', '2006-05-31')['start']);
    }


    #[DataProvider('noAdministratorProvider')]
    public function testWhoIsNoAdministratorOnlyReadsTheCalendar(string $who) : void
    {
        $this->loginWithForgedPhpBBCookies( $this->findUserWhoIsNoAdministrator($who) );
        $this->assertTheCalendarIsReadOnly();
    }


    public function testAVisitorOnlyReadsTheCalendar() : void { $this->assertTheCalendarIsReadOnly(); }


    public function testADraftHasNoDateToSet() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        static::$client->request('POST', $this->setPublishedAtUrl($articleId), ['publishedAt' => '2005-06-07T08:09']);

        $this->assertTextResponse(Response::HTTP_FORBIDDEN, "🚨 Non hai i permessi per modificare la data di pubblicazione di questo articolo");
        $this->assertNull($this->storedPublishedAt($articleId));
        $this->assertSame(PublishingStatus::DRAFT->value, $this->storedValue($articleId, 'publishing_status'));
    }


    public static function noDateProvider() : array
    {
        return [
            'a word'                    => [['publishedAt' => 'abc']],
            'empty'                     => [['publishedAt' => '']],
            'missing'                   => [[]],
            'a space for the T'         => [['publishedAt' => '2005-06-07 08:09']],
            'with the seconds'          => [['publishedAt' => '2005-06-07T08:09:10']],
            'no such day'               => [['publishedAt' => '2005-02-31T08:09']],
            // the last Sunday of March in Rome: the clock goes from 02:00 to 03:00
            'the hour that is skipped'  => [['publishedAt' => '2005-03-27T02:30']]
        ];
    }


    #[DataProvider('noDateProvider')]
    public function testAValueThatIsNoDateIsTheClientsMistake(array $arrParameters) : void
    {
        $articleId = $this->createPublishedArticleOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        static::$client->request('POST', $this->setPublishedAtUrl($articleId), $arrParameters);

        $this->assertTextResponse(Response::HTTP_BAD_REQUEST, "🚨 Data di pubblicazione non valida.");
        $this->assertSame(self::PUBLISHED_AT, $this->storedPublishedAt($articleId));
    }


    public function testAListWhereOneDateIsDueIsTheClientsMistake() : void
    {
        $articleId = $this->createPublishedArticleOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_DEFAULT_ADMIN);

        static::$client->request('POST', $this->setPublishedAtUrl($articleId), ['publishedAt' => ['2005-06-07T08:09']]);

        $this->assertSame(Response::HTTP_BAD_REQUEST, static::$client->getResponse()->getStatusCode());
        $this->assertSame(self::PUBLISHED_AT, $this->storedPublishedAt($articleId));
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🔄 An edit made elsewhere, while the page is open ***">
    public function testTheEditorsPageCarriesTheRevisionTheServerAnswers() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        $page       = $this->requestTheArticlePage($articleId);
        $article    = $page->filter('article');

        $this->assertSame($this->askRevision($articleId), $article->attr('data-revision'));
        $this->assertSame($this->revisionUrl($articleId, UrlGeneratorInterface::ABSOLUTE_PATH), $article->attr('data-revision-url'));

        // Firefox would put the old title back in the field after the page reloads, and the next save would store it
        $this->assertSame('off', $page->filter('textarea[data-tli-editable-id="title"]')->attr('autocomplete'));

        // what StatusBar.setChangedElsewhere() shows, hidden until then
        $this->assertCount(1, $page->filter('#tli-article-saving-status-bar .tli-changed-elsewhere.collapse'));
        $this->assertCount(1, $page->filter('.tli-changed-elsewhere .tli-reload-article'));
        $this->assertCount(1, $page->filter('.tli-changed-elsewhere .tli-overwrite-article'));
    }


    public function testWhoMayNotEditTheArticleGetsNoRevision() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies( $this->findRegisteredUserWhoIsNoAuthor() );

        $article = $this->requestTheArticlePage($articleId)->filter('article');
        $this->assertNull( $article->attr('data-revision') );
        $this->assertNull( $article->attr('data-revision-url') );

        static::$client->request('GET', $this->revisionUrl($articleId));
        $this->assertTextResponse(Response::HTTP_FORBIDDEN, "🚨 Non hai i permessi per modificare questo articolo");

        // logged out: the page stops asking until its author comes back to it
        static::$client->getCookieJar()->clear();
        static::$client->request('GET', $this->revisionUrl($articleId));
        $this->assertTextResponse(Response::HTTP_FORBIDDEN, "🚨 Per accedere a questa risorsa devi eseguire login");
    }


    public function testADeletedArticleHasNoRevision() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);
        static::deleteTestArticles(self::FIXTURE_TITLE_PREFIX, [$articleId]);
        // the first request shares this process's entity manager, which still has the article
        static::getEntityManager()->clear();

        static::$client->request('GET', $this->revisionUrl($articleId));
        $this->assertSame(Response::HTTP_NOT_FOUND, static::$client->getResponse()->getStatusCode());
    }


    public static function editInTheDatabaseProvider() : array
    {
        return [
            // updated_at isn't touched: an edit made with a query often leaves it as it is
            'the body'              => ["body = '<p>Modificato altrove</p>'", true],
            'one letter\'s case'    => ["body = REPLACE(body, 'Testo', 'testo')", true],
            'the title'             => ["title = CONCAT(title, ' (modificato altrove)')", true],
            // the comments topic's sync, a visit, a change of status: the text is the same, the page must not reload
            'the update date'       => ["updated_at = '2030-01-02 03:04:05'", false],
            'the comments sync'     => ["comments_topic_needs_update = 1 - comments_topic_needs_update", false],
            'the views'             => ["views = views + 1", false],
            'the status'            => ["publishing_status = " . PublishingStatus::READY_FOR_REVIEW->value, false]
        ];
    }


    #[DataProvider('editInTheDatabaseProvider')]
    public function testTheRevisionFollowsTheStoredTextOnly(string $sqlSet, bool $expectedChange) : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);
        $this->saveOk($articleId, '<p>Testo di prova</p>');

        $before = $this->askRevision($articleId);
        $this->editInTheDatabase($articleId, $sqlSet);
        $after  = $this->askRevision($articleId);

        $expectedChange ? $this->assertNotSame($before, $after) : $this->assertSame($before, $after);
    }


    public function testTheRevisionTellsTheTitleFromTheBody() : void
    {
        $fxRevision = function(string $title, string $body) : string {

            $article = static::getFactory()->createArticleEditor();
            $article->getEntity()->setTitle($title)->setBody($body);
            return $article->getContentRevision();
        };

        $this->assertNotSame( $fxRevision('ab', 'c'), $fxRevision('a', 'bc') );
        $this->assertSame( $fxRevision('ab', 'c'), $fxRevision('ab', 'c') );
    }


    public function testASaveFromAStalePageIsRefusedAndStoresNothing() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        $pageRevision = $this->saveOk($articleId, '<p>Testo di partenza</p>')['revision'];
        $this->editInTheDatabase($articleId, "body = '<p>Modificato altrove</p>', updated_at = '2020-01-02 03:04:05'");
        $storedBefore = $this->storedArticle($articleId);

        $this->requestSave($articleId, '<p>Testo scritto nel browser</p>', ['revision' => $pageRevision]);

        $this->assertTextResponse(
            Response::HTTP_PRECONDITION_FAILED,
            "🚨 Non è stato salvato nulla: l'articolo è stato modificato altrove dopo che hai aperto questa pagina."
        );
        $this->assertSame($storedBefore, $this->storedArticle($articleId));

        // still refused at the second try, and with the title alone changed elsewhere
        $this->requestSave($articleId, '<p>Testo scritto nel browser</p>', ['revision' => $pageRevision]);
        $this->assertSame(Response::HTTP_PRECONDITION_FAILED, static::$client->getResponse()->getStatusCode());

        $pageRevision = $this->askRevision($articleId);
        $this->editInTheDatabase($articleId, "title = CONCAT(title, '-altrove')");
        $this->requestSave($articleId, '<p>Testo scritto nel browser</p>', ['revision' => $pageRevision]);
        $this->assertSame(Response::HTTP_PRECONDITION_FAILED, static::$client->getResponse()->getStatusCode());
        $this->assertSame('<p>Modificato altrove</p>', $this->storedArticle($articleId)['body']);
    }


    public function testEachSaveAnswersTheRevisionForTheNextOne() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        $revision = $this->requestTheArticlePage($articleId)->filter('article')->attr('data-revision');

        // the server corrects the text as it saves it ("perchè", the arrow): the revision is the one of what it stored
        foreach(['<p>Primo: perchè no</p>', '<p>Secondo -> terzo</p>', '<p>Terzo</p>'] as $body) {

            $previous   = $revision;
            $revision   = $this->saveOk($articleId, $body, ['revision' => $revision])['revision'];

            $this->assertNotSame($previous, $revision);
            $this->assertSame($this->askRevision($articleId), $revision);
        }

        $this->assertSame('<p>Terzo</p>', $this->storedArticle($articleId)['body']);
    }


    // "Salva lo stesso", and the scripts that save like the editor does (the tli-unlinked-downloads skill)
    public function testASaveWithoutRevisionOverwritesAnEditMadeElsewhere() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        $this->saveOk($articleId, '<p>Testo di partenza</p>');
        $this->editInTheDatabase($articleId, "body = '<p>Modificato altrove</p>'");

        $json = $this->saveOk($articleId, '<p>Testo scritto nel browser</p>');
        $this->assertSame('<p>Testo scritto nel browser</p>', $this->storedArticle($articleId)['body']);
        $this->assertSame($this->askRevision($articleId), $json['revision']);
    }


    // the answer of the first save got lost: the page tries again with the revision it had before
    public function testASecondTryOfTheSameSaveIsNoEditMadeElsewhere() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        $revision   = $this->askRevision($articleId);
        $first      = $this->saveOk($articleId, '<p>Testo -> salvato</p>', ['revision' => $revision]);
        $second     = $this->saveOk($articleId, '<p>Testo -> salvato</p>', ['revision' => $revision]);

        $this->assertNotSame($revision, $first['revision']);
        $this->assertSame($first['revision'], $second['revision']);
    }


    public static function noRevisionProvider() : array
    {
        return [
            'empty'     => ['', Response::HTTP_PRECONDITION_FAILED],
            'a word'    => ['null', Response::HTTP_PRECONDITION_FAILED],
            'a list'    => [['x'], Response::HTTP_BAD_REQUEST]
        ];
    }


    #[DataProvider('noRevisionProvider')]
    public function testAValueThatIsNoRevisionSavesNothing(string|array $revision, int $expectedStatusCode) : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);
        $storedBefore = $this->storedArticle($articleId);

        $this->requestSave($articleId, '<p>Testo</p>', ['revision' => $revision]);

        $this->assertSame($expectedStatusCode, static::$client->getResponse()->getStatusCode());
        $this->assertSame($storedBefore, $this->storedArticle($articleId));
    }


    // the page's text stays the one it was: with a new revision, it would no longer notice the edit made elsewhere
    public function testOnlyASaveAnswersARevision() : void
    {
        $articleId = $this->createDraftOfTheTester();
        $this->loginWithForgedPhpBBCookies(User::ID_TESTER);

        $arrAnswers = [
            $this->postOk( $this->setAiBadgeUrl($articleId), ['aiBadge' => '1'] ),
            $this->postOk( $this->changeFormatUrl($articleId, ArticleFormat::NEWS->value) ),
            $this->postOk( $this->setPublishingStatusUrl($articleId), ['status' => PublishingStatus::DRAFT->value] )
        ];

        foreach($arrAnswers as $json) {
            $this->assertArrayNotHasKey('revision', $json);
        }
    }


    private function requestTheArticlePage(int $articleId) : Crawler
    {
        // a draft answers 503, its page included
        return static::$client->request('GET', static::getArticle($articleId)->getUrl());
    }


    private function revisionUrl(int $articleId, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        return $this->generateUrl('app_editor_article_revision', ['articleId' => $articleId], $urlType);
    }


    private function askRevision(int $articleId) : string
    {
        static::$client->request('GET', $this->revisionUrl($articleId));
        $response = static::$client->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string)$response->getContent());

        $arrJson = json_decode((string)$response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['revision'], array_keys($arrJson));

        return $arrJson['revision'];
    }


    private function saveParameters(int $articleId, string $body) : array
    {
        return ['title' => $this->storedArticle($articleId)['title'], 'body' => $body];
    }


    private function requestSave(int $articleId, string $body, array $arrParameters = []) : void
    {
        static::$client->request('POST', $this->saveUrl($articleId), $this->saveParameters($articleId, $body) + $arrParameters);
    }


    private function saveOk(int $articleId, string $body, array $arrParameters = []) : array
    {
        $json = $this->postOk($this->saveUrl($articleId), $this->saveParameters($articleId, $body) + $arrParameters);
        $this->assertStringStartsWith('✅ OK! Articolo salvato', $json['message']);
        return $json;
    }


    private function saveUrl(int $articleId) : string
    {
        return $this->generateUrl('app_editor_article_update', ['articleId' => $articleId]);
    }


    private function editInTheDatabase(int $articleId, string $sqlSet) : void
    {
        $this->assertSame(1, $this->getConnection()->executeStatement("UPDATE article SET $sqlSet WHERE id = ?", [$articleId]));
    }


    private function storedArticle(int $articleId) : array
    {
        $arrArticle =
            $this->getConnection()->fetchAssociative("SELECT title, body, abstract, updated_at FROM article WHERE id = ?", [$articleId]);

        $this->assertIsArray($arrArticle);
        return $arrArticle;
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 requests ***">
    private function changeFormatUrl(int $articleId, int $format) : string
    {
        return $this->generateUrl('app_editor_article_change-format', ['articleId' => $articleId, 'format' => $format]);
    }


    private function setAiBadgeUrl(int $articleId, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        return $this->generateUrl('app_editor_article_set-ai-badge', ['articleId' => $articleId], $urlType);
    }


    private function setPublishingStatusUrl(int $articleId) : string
    {
        return $this->generateUrl('app_editor_article_set-publishing-status', ['articleId' => $articleId]);
    }


    private function setPublishedAtUrl(int $articleId, int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
    {
        return $this->generateUrl('app_editor_article_set-published-at', ['articleId' => $articleId], $urlType);
    }


    private function postOk(string $url, array $arrParameters = []) : array
    {
        static::$client->request('POST', $url, $arrParameters);
        $response = static::$client->getResponse();

        $this->assertSame(
            Response::HTTP_OK, $response->getStatusCode(), "POST $url failed: " . mb_substr((string)$response->getContent(), 0, 300)
        );

        $arrJson = json_decode((string)$response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        foreach(self::JSON_KEYS as $key) {
            $this->assertArrayHasKey($key, $arrJson, "The editor's JavaScript reads \"$key\" from the answer of $url");
        }

        return $arrJson;
    }


    // what StatusBar.setError() shows: the text of the answer
    private function assertTextResponse(int $expectedStatusCode, string $expectedText) : void
    {
        $response = static::$client->getResponse();
        $this->assertSame($expectedStatusCode, $response->getStatusCode(), (string)$response->getContent());
        $this->assertSame($expectedText, $response->getContent());
    }


    private function storedValue(int $articleId, string $column) : int
    {
        return (int)$this->getConnection()->fetchOne("SELECT `$column` FROM article WHERE id = ?", [$articleId]);
    }


    private function storedPublishedAt(int $articleId) : ?string
    {
        $publishedAt = $this->getConnection()->fetchOne("SELECT published_at FROM article WHERE id = ?", [$articleId]);
        $this->assertNotFalse($publishedAt, "Article $articleId not found");
        return $publishedAt;
    }


    // who set the article's AI badge, one per link: none without the badge
    private function storedAiBadgeUserIds(int $articleId) : array
    {
        return array_map(intval(...),
            $this->getConnection()->fetchFirstColumn(
                "SELECT user_id FROM article_badge WHERE article_id = ? AND badge_id = ?", [$articleId, Badge::ID_AI]
            )
        );
    }


    // the article's event, as the calendar's page asks for the ones of a month
    private function findInTheCalendar(int $articleId, string $start, string $end) : array
    {
        static::$client->request('GET', $this->generateUrl('app_calendar_events', ['start' => $start, 'end' => $end]));
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());

        $arrEvents = json_decode((string)static::$client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $event = array_find($arrEvents, fn(array $event) => $event['id'] === $articleId);
        $this->assertNotNull($event, "Article $articleId is not in the calendar from $start to $end");
        return $event;
    }


    // without the address that moves an article, calendar.js makes nothing draggable
    private function assertTheCalendarIsReadOnly() : void
    {
        $calendar = static::$client->request('GET', $this->generateUrl('app_calendar'))->filter('#calendar');
        $this->assertSame(Response::HTTP_OK, static::$client->getResponse()->getStatusCode());
        $this->assertCount(1, $calendar);

        $this->assertNull($calendar->attr('data-set-published-at-url'));
        $this->assertNotEmpty($calendar->attr('data-max-date'));
    }


    // what ai-badge.js reads from the page, and the badge above the text, in the box ArticleMeta.update() fills
    private function assertTheAiMenuAndTheBadgeOnThePage(int $articleId, bool $expectedAiBadge) : void
    {
        $crawler = static::$client->request('GET', static::getFactory()->createArticle()->load($articleId)->getUrl());

        $article = $crawler->filter('article[data-set-ai-badge-url]');
        $this->assertCount(1, $article, "The \"Uso AI\" menu gets no address from the page of article $articleId");
        $this->assertSame($this->setAiBadgeUrl($articleId, UrlGeneratorInterface::ABSOLUTE_PATH), $article->attr('data-set-ai-badge-url'));
        $this->assertSame($expectedAiBadge ? '1' : '0', $article->attr('data-ai-badge'));

        $this->assertCount(
            $expectedAiBadge ? 1 : 0, $crawler->filter('#tli-article-badges #tli-badge-' . Badge::ID_AI . '-text')
        );
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 👷 Fixtures: the article, the forged phpBB login ***">
    private function createDraftOfTheTester() : int
    {
        $factory = static::getFactory();

        $article =
            $factory->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                ->addAuthor( $factory->createUser()->load(User::ID_TESTER) )
                ->save();

        return $this->arrArticleIds[] = $article->getId();
    }


    private function createPublishedArticleOfTheTester() : int
    {
        $factory = static::getFactory();

        $article =
            $factory->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                ->setPublishingStatus(PublishingStatus::PUBLISHED)
                ->setPublishedAt( new DateTimeImmutable(self::PUBLISHED_AT) )
                ->addAuthor( $factory->createUser()->load(User::ID_TESTER) )
                ->save();

        return $this->arrArticleIds[] = $article->getId();
    }


    // the tester, author of the articles here, or a member of the staff who isn't an administrator, from the copy of the
    // forum: the groups of App\Entity\PhpBB\User::getRoles(), read as the login reads them
    private function findUserWhoIsNoAdministrator(string $who) : int
    {
        if( $who === 'author' ) {
            return User::ID_TESTER;
        }

        $memberOf = fn(string $groupNames) => "
            SELECT 1 FROM " . $this->forumTable('user_group') . " AS user_group
            INNER JOIN " . $this->forumTable('groups') . " AS `groups` ON `groups`.group_id = user_group.group_id
            WHERE user_group.user_id = users.user_id AND user_group.user_pending = 0 AND `groups`.group_name IN($groupNames)
        ";

        // user_type 0: a normal user, no founder (3), whom the login takes
        $userId =
            $this->getConnection()->fetchOne("
                SELECT users.user_id FROM " . $this->forumTable('users') . " AS users
                WHERE
                    users.user_type = 0 AND
                    EXISTS(" . $memberOf("'TLI-Staff', 'GLOBAL_MODERATORS'") . ") AND
                    NOT EXISTS(" . $memberOf("'ADMINISTRATORS'") . ")
                ORDER BY users.user_id LIMIT 1
            ");

        if( $userId === false ) {
            $this->markTestSkipped("The forum has no member of the staff who isn't an administrator");
        }

        return (int)$userId;
    }


    // a plain registered user other than the tester: no author of the articles here, no staff
    private function findRegisteredUserWhoIsNoAuthor() : int
    {
        $userId =
            $this->getConnection()->fetchOne("
                SELECT users.user_id FROM " . $this->forumTable('users') . " AS users
                WHERE
                    users.user_type = 0 AND users.user_id <> ? AND
                    NOT EXISTS(
                        SELECT 1 FROM " . $this->forumTable('user_group') . " AS user_group
                        INNER JOIN " . $this->forumTable('groups') . " AS `groups` ON `groups`.group_id = user_group.group_id
                        WHERE
                            user_group.user_id = users.user_id AND
                            `groups`.group_name IN('ADMINISTRATORS', 'TLI-Staff', 'GLOBAL_MODERATORS')
                    )
                ORDER BY users.user_id LIMIT 1
            ", [User::ID_TESTER]);

        $this->assertNotFalse($userId, "The forum has no registered user other than the tester");
        return (int)$userId;
    }


    /**
     * A fresh browser authenticated as $userId. Symfony-side cookie auth (UserRepository::findOneByUserIdAndAutologinKey)
     * only needs the phpbb_sessions_keys row (key_id = md5 of the raw "k" cookie); the phpbb_sessions row is for
     * phpBB's own pages
     */
    private function loginWithForgedPhpBBCookies(int $userId) : void
    {
        static::ensureKernelShutdown();
        static::$client = static::createClient();
        static::$client->setServerParameter('HTTP_HOST', $_ENV["APP_SITE_DOMAIN"]);
        static::$client->setServerParameter('HTTPS', 'https');

        $conn = $this->getConnection();

        $conn->executeStatement(
            "REPLACE INTO " . $this->forumTable('sessions') . "
                (session_id, session_user_id, session_last_visit, session_start, session_time,
                 session_ip, session_browser, session_forwarded_for, session_page, session_autologin)
            VALUES (?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), '127.0.0.1', 'phpunit', '', 'index.php', 1)",
            [$this->fakeSessionId($userId), $userId]
        );

        $conn->executeStatement(
            "REPLACE INTO " . $this->forumTable('sessions_keys') . " (key_id, user_id, last_ip, last_login)
            VALUES (MD5(?), ?, '127.0.0.1', UNIX_TIMESTAMP())",
            [self::FAKE_PHPBB_RAW_KEY_PREFIX . $userId, $userId]
        );

        $this->arrForgedUserIds[] = $userId;

        $cookieBasename = phpBBCookiesAuthenticator::COOKIE_BASENAME_PHPBB;
        $cookieJar      = static::$client->getCookieJar();
        $cookieJar->set( new Cookie($cookieBasename . 'u',   (string)$userId) );
        $cookieJar->set( new Cookie($cookieBasename . 'sid', $this->fakeSessionId($userId)) );
        $cookieJar->set( new Cookie($cookieBasename . 'k',   self::FAKE_PHPBB_RAW_KEY_PREFIX . $userId) );
    }


    // any 32-char id works: the Symfony-side lookup only joins sessions + sessions_keys by exact value
    private function fakeSessionId(int $userId) : string { return md5(self::class . $userId); }


    #[\Override]
    protected function tearDown() : void
    {
        $conn = $this->getConnection();

        // with their junctions and search documents; a run stopped half-way is swept by title
        static::deleteTestArticles(self::FIXTURE_TITLE_PREFIX, $this->arrArticleIds);

        foreach($this->arrForgedUserIds as $userId) {

            $conn->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions') . " WHERE session_id = ? AND session_user_id = ?",
                [$this->fakeSessionId($userId), $userId]
            );

            $conn->executeStatement(
                "DELETE FROM " . $this->forumTable('sessions_keys') . " WHERE key_id = MD5(?) AND user_id = ?",
                [self::FAKE_PHPBB_RAW_KEY_PREFIX . $userId, $userId]
            );
        }

        parent::tearDown();
    }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }


    private function forumTable(string $tableName) : string
    {
        return $_ENV["APP_FORUM_DB_NAME"] . ".phpbb_" . $tableName;
    }
    //</editor-fold>
}
