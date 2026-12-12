<?php
namespace App\Tests\ZZ_Commands;

use App\Command\ChristmasArticleGeneratorCommand;
use App\Entity\PhpBB\Forum;
use App\Entity\PhpBB\Topic as TopicEntity;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\Tag;
use App\Service\PhpBB\Topic;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
use Meilisearch\Bundle\SearchManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\DomCrawler\Crawler;
use TurboLabIt\BaseCommand\Service\Options;


/**
 * Every run of ChristmasArticleGenerator is in this class: the command locks itself while it runs, and a run in
 * another class (another ParaTest worker) would find the lock taken.
 *
 * The runs at a set clock are in 2037, a year dev0's data has nothing in (ArticleLoadingTest uses 2035,
 * ArticlePlannerTest 2036), inside a transaction rolled back after each test: the articles, and the comments topics
 * they get, are seen by this connection only
 */
class ChristmasArticleGeneratorTest extends BaseT
{
    use ClockSensitiveTrait;

    private const int YEAR = 2037;

    // the tags of the "Vedi tutti gli articoli con il tag" links, in their order in the article
    private const array LINKED_TAG_IDS = [Tag::ID_TURBOLAB_IT, Tag::ID_WINDOWS, Tag::ID_LINUX, Tag::ID_ANDROID, Tag::ID_HARDWARE];

    // the articles a test wrote: the search index isn't in the transaction, so their documents go by hand
    private array $arrArticlesToUnindex = [];


    public function testChristmasArticleGeneratorCommand() : void
    {
        $command = static::getService(ChristmasArticleGeneratorCommand::class);
        $result = $command->run( new ArrayInput([]), new ConsoleOutput() );
        $this->assertEquals(ChristmasArticleGeneratorCommand::SUCCESS, $result);
    }


    /** the years whose edition gave a date, then the next ones, with Christmas on every day of the week */
    public static function resumeDayProvider() : iterable
    {
        yield '2014, Christmas on Thursday (article 520)'   => [2014, 'lunedì 29 dicembre'];
        yield '2015, on Friday (article 750)'               => [2015, 'lunedì 28 dicembre'];
        yield '2016, on Sunday (article 1119)'              => [2016, 'martedì 27 dicembre'];
        yield '2019, on Wednesday (article 2455)'           => [2019, 'lunedì 30 dicembre'];
        yield '2020, on Friday (article 3117)'              => [2020, 'lunedì 28 dicembre'];
        // its note gave "martedì 27 dicembre", the 2016 sentence as it was: the articles came back on the 27th, a Wednesday
        yield '2023, on Monday (article 3987)'              => [2023, 'mercoledì 27 dicembre'];
        yield '2024, on Wednesday (article 4256)'           => [2024, 'lunedì 30 dicembre'];
        yield '2025, on Thursday (article 4470)'            => [2025, 'lunedì 29 dicembre'];
        yield '2026, on Friday'                             => [2026, 'lunedì 28 dicembre'];
        yield '2027, on Saturday'                           => [2027, 'lunedì 27 dicembre'];
        yield '2028, on Monday'                             => [2028, 'mercoledì 27 dicembre'];
        // out on Sunday the 23rd, the last day of its week: the next one starts with the 24th, the 25th and the 26th
        yield '2029, on Tuesday'                            => [2029, 'giovedì 27 dicembre'];
    }


    #[DataProvider('resumeDayProvider')]
    public function testTheNoteSaysWhenTheArticlesComeBack(int $year, string $expectedDay) : void
    {
        $this->assertSame( $expectedDay, self::getCommand()->getPublishingResumesOn($year) );
    }


    public function testTheFirstRunCreatesTheArticleWithItsTopic() : void
    {
        // the night of 7 December
        static::mockTime( new DateTimeImmutable(self::YEAR . '-12-07 23:58') );
        $this->beginFixtures();

        $this->assertNull( $this->fetchEdition(self::YEAR), "Fixture: dev0 has a Christmas article in " . self::YEAR );

        // a dry run saves nothing, and opens no topic
        $this->runGenerator(true);
        $this->assertNull( $this->fetchEdition(self::YEAR), "The dry run saved the article" );
        $this->assertSame( 0, $this->countTopicsOf(self::YEAR), "The dry run opened a topic" );

        $this->runGenerator();
        $edition = $this->fetchEdition(self::YEAR);

        $this->assertNotNull($edition, "The run created no article");
        $this->arrArticlesToUnindex[] = static::getFactory()->createArticle()->load( (int)$edition['id'] )->getEntity();

        $this->assertSame(PublishingStatus::PUBLISHED->value, (int)$edition['publishing_status']);
        $this->assertSame(self::YEAR . '-12-23 00:00:00', $edition['published_at']);
        $this->assertStringContainsString('a partire da <strong>lunedì 28 dicembre</strong>', $edition['body']);

        $topicId = $this->assertCommentsTopic($edition);

        // the next night's run finds the article and keeps its topic
        $this->runGenerator();
        $this->assertSame( $topicId, (int)$this->fetchEdition(self::YEAR)['comments_topic_id'] );
        $this->assertSame( 1, $this->countTopicsOf(self::YEAR) );
    }


    public function testAnArticleLeftWithoutTopicGetsItOnTheNextRun() : void
    {
        // a later run, on an article without a topic, as the 2025 edition was left; and the edition of the year before
        static::mockTime( new DateTimeImmutable(self::YEAR . '-12-20 23:58') );
        $this->beginFixtures();

        $this->buildEdition(self::YEAR - 1);
        $this->buildEdition(self::YEAR);

        $lastYears  = $this->fetchEdition(self::YEAR - 1);
        $thisYears  = $this->fetchEdition(self::YEAR);

        $this->runGenerator();

        $edition = $this->fetchEdition(self::YEAR);
        $this->assertSame($thisYears['id'], $edition['id'], "The run didn't update this year's article");
        $this->assertCommentsTopic($edition);

        $this->assertSame( $lastYears, $this->fetchEdition(self::YEAR - 1), "The run changed an earlier year's article" );
    }


    public function testTheLogNamesEachArticleItLoaded() : void
    {
        static::mockTime( new DateTimeImmutable(self::YEAR . '-12-07 23:58') );
        $this->beginFixtures();

        $output = $this->runGenerator();
        $this->arrArticlesToUnindex[] =
            static::getFactory()->createArticle()->load( (int)$this->fetchEdition(self::YEAR)['id'] )->getEntity();

        foreach(['Newsletter' => Article::ID_NEWSLETTER, 'How-to-join' => Article::ID_HOW_TO_JOIN] as $name => $articleId) {

            $title = static::getArticle($articleId)->getTitle();
            $this->assertStringContainsString("$name article loaded ($title)", $output);
        }
    }


    /** a night before the edition goes out on the 23rd, and one after it */
    public static function laterRunProvider() : iterable
    {
        yield 'the 20th, before it goes out'    => [self::YEAR . '-12-20 23:58'];
        yield 'the 27th, after it went out'     => [self::YEAR . '-12-27 23:58'];
    }


    /**
     * The edition is one of the year's articles, tagged TurboLab.it: the 2025 one (article 4470) linked itself under
     * "Le novità che riguardano TurboLab.it" and counted itself, among the articles and for its author
     */
    #[DataProvider('laterRunProvider')]
    public function testTheArticleNeitherListsNorCountsItself(string $laterRunAt) : void
    {
        // the first run, on 7 December, creates the edition; the later ones find it among the year's articles
        static::mockTime( new DateTimeImmutable(self::YEAR . '-12-07 23:58') );
        $this->beginFixtures();

        $article = $this->buildArticle("Fixture: un articolo su TurboLab.it uscito nel " . self::YEAR, self::YEAR . '-03-02 00:00:00');
        $this->runGenerator();
        $editionId = $this->trackEdition();

        static::mockTime( new DateTimeImmutable($laterRunAt) );
        $this->runGenerator();
        $edition = $this->crawlEdition();

        $this->assertStringNotContainsString(
            "==###contenuto::id::$editionId###==", $this->fetchEdition(self::YEAR)['body'], "The article links itself"
        );

        $this->assertSame( [$this->buildArticlePlaceholder($article)], $this->getTliLinks($edition) );

        $this->assertStringContainsString(
            'ha proposto 1 articoli/guide e 0 notizie/segnalazioni, per un totale complessivo di 1 pubblicazioni',
            $this->getCounts($edition), "The article counts itself"
        );

        $this->assertSame( [$this->getEditionAuthorName() . ' - 1 pubblicazione'], $this->getAuthorLines($edition) );
    }


    /**
     * From the 23rd the edition is out: an article due later would be in it, title and link, before its own date. It
     * gets in the night it comes out, since the command runs every night until the 31st
     */
    public function testAnArticleNotOutYetIsNeitherListedNorCounted() : void
    {
        static::mockTime( new DateTimeImmutable(self::YEAR . '-12-07 23:58') );
        $this->beginFixtures();

        $articleOut = $this->buildArticle("Fixture: un articolo su TurboLab.it già uscito", self::YEAR . '-03-02 00:00:00');
        $articleDue = $this->buildArticle("Fixture: un articolo su TurboLab.it in uscita", self::YEAR . '-12-29 00:00:00');
        $this->runGenerator();
        $this->trackEdition();

        static::mockTime( new DateTimeImmutable(self::YEAR . '-12-27 23:58') );
        $this->runGenerator();
        $edition = $this->crawlEdition();

        $tliLinks = $this->getTliLinks($edition);
        $this->assertNotContains( $this->buildArticlePlaceholder($articleDue), $tliLinks, "The article lists one not out yet" );
        $this->assertSame( [$this->buildArticlePlaceholder($articleOut)], $tliLinks );

        $this->assertStringContainsString(
            'ha proposto 1 articoli/guide e 0 notizie/segnalazioni, per un totale complessivo di 1 pubblicazioni',
            $this->getCounts($edition)
        );

        $this->assertSame( [$this->getEditionAuthorName() . ' - 1 pubblicazione'], $this->getAuthorLines($edition) );

        // the night it's out
        static::mockTime( new DateTimeImmutable(self::YEAR . '-12-29 23:58') );
        $this->runGenerator();
        $edition = $this->crawlEdition();

        $this->assertEqualsCanonicalizing(
            [$this->buildArticlePlaceholder($articleOut), $this->buildArticlePlaceholder($articleDue)],
            $this->getTliLinks($edition)
        );

        $this->assertStringContainsString(
            'ha proposto 2 articoli/guide e 0 notizie/segnalazioni, per un totale complessivo di 2 pubblicazioni',
            $this->getCounts($edition)
        );

        $this->assertSame( [$this->getEditionAuthorName() . ' - 2 pubblicazioni'], $this->getAuthorLines($edition) );
    }


    /**
     * The links were TLI1's addresses (http://turbolab.it/tag/windows), stored as written and two redirects away from
     * the tag. As any link to a tag, they're stored as a placeholder and shown with the tag's URL of the moment
     */
    public function testTheTagLinksAreTheTagsOwn() : void
    {
        static::mockTime( new DateTimeImmutable(self::YEAR . '-12-07 23:58') );
        $this->beginFixtures();

        $this->runGenerator();
        $editionId = $this->trackEdition();

        $this->assertSame(
            array_map( fn(int $tagId) => "==###tag::id::$tagId###==", self::LINKED_TAG_IDS ),
            $this->getTagLinks( $this->crawlEdition() )
        );

        $bodyForDisplay = static::getFactory()->createArticle()->load($editionId)->getBodyForDisplay();
        $this->assertSame(
            array_map( fn(int $tagId) => static::getTag($tagId)->getUrl(), self::LINKED_TAG_IDS ),
            $this->getTagLinks( $this->crawl($bodyForDisplay) )
        );
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        if( !empty($this->arrArticlesToUnindex) ) {

            static::getService(SearchManagerInterface::class)->remove($this->arrArticlesToUnindex);
            $this->arrArticlesToUnindex = [];
        }

        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    private static function getCommand() : ChristmasArticleGeneratorCommand
    {
        return static::getService(ChristmasArticleGeneratorCommand::class);
    }


    private function runGenerator(bool $dryRun = false) : string
    {
        $output = new BufferedOutput();
        $result = self::getCommand()->run( new ArrayInput($dryRun ? ['--' . Options::CLI_OPT_DRY_RUN => true] : []), $output );
        $text   = $output->fetch();

        $this->assertSame(ChristmasArticleGeneratorCommand::SUCCESS, $result, $text);

        return $text;
    }


    // the transaction tearDown() rolls back: the fixtures are seen by this connection only
    private function beginFixtures() : void { static::getEntityManager()->getConnection()->beginTransaction(); }


    // an edition as the command saves it, without the comments topic
    private function buildEdition(int $year) : void
    {
        $article =
            $this->buildArticle(
                ChristmasArticleGeneratorCommand::ARTICLE_TITLE . " (edizione $year)", "$year-12-23 00:00:00",
                "<p>Nel corso del $year, TurboLab.it ha proposto...</p>"
            );

        $this->assertNull( $article->getCommentsTopic() );
    }


    // an article as the edition is: tagged TurboLab.it, by the edition's author
    private function buildArticle(string $title, string $publishedAt, ?string $body = null) : ArticleEditor
    {
        $author = static::getUser(User::ID_DEFAULT_ADMIN);

        $article =
            static::getFactory()->createArticleEditor()
                ->setTitle($title)
                ->addAuthor($author)
                ->addTag( static::getTag(Tag::ID_TURBOLAB_IT), $author )
                ->setFormat(ArticleFormat::ARTICLE)
                ->setBody( $body ?? "<p>$title</p>" )
                ->setPublishedAt( new DateTimeImmutable($publishedAt) )
                ->setPublishingStatus(PublishingStatus::PUBLISHED)
                ->save();

        $this->arrArticlesToUnindex[] = $article->getEntity();

        return $article;
    }


    // the edition the run created: its search document goes in tearDown()
    private function trackEdition() : int
    {
        $editionId = (int)$this->fetchEdition(self::YEAR)['id'];
        $this->arrArticlesToUnindex[] = static::getFactory()->createArticle()->load($editionId)->getEntity();

        return $editionId;
    }


    private function getEditionAuthorName() : string { return static::getUser(User::ID_DEFAULT_ADMIN)->getUsername(); }


    // how the stored body links an article
    private function buildArticlePlaceholder(Article $article) : string
        { return '==###contenuto::id::' . $article->getId() . '###=='; }


    private function crawl(string $html) : Crawler
    {
        $crawler = new Crawler();
        $crawler->addHtmlContent($html);

        return $crawler;
    }


    // the year's edition as the database has it: the links to articles and tags are placeholders
    private function crawlEdition() : Crawler { return $this->crawl( $this->fetchEdition(self::YEAR)['body'] ); }


    // the links under "Le novità che riguardano TurboLab.it": the year's articles tagged TurboLab.it
    private function getTliLinks(Crawler $edition) : array
    {
        return
            $edition
                ->filterXPath('//h2[contains(., "Le novità che riguardano TurboLab.it")]/following-sibling::ul[1]//a')
                ->each( fn(Crawler $a) => $a->attr('href') );
    }


    // the sentence with the year's numbers, its spaces normalized
    private function getCounts(Crawler $edition) : string
        { return $edition->filterXPath('//p[contains(., "ha proposto")]')->text(); }


    // the lines under "Gli autori più attivi": name and publications of the year
    private function getAuthorLines(Crawler $edition) : array
    {
        return
            $edition
                ->filterXPath('//p[contains(., "Gli autori più attivi")]/following-sibling::ul[1]/li')
                ->each( fn(Crawler $li) => $li->text() );
    }


    // the "Vedi tutti gli articoli con il tag" links, in their order in the article
    private function getTagLinks(Crawler $body) : array
    {
        return
            $body
                ->filterXPath('//p[contains(., "Vedi tutti gli articoli con il tag")]/a')
                ->each( fn(Crawler $a) => $a->attr('href') );
    }


    // the year's edition as the database has it in this transaction
    private function fetchEdition(int $year) : ?array
    {
        $edition =
            static::getEntityManager()->getConnection()->fetchAssociative(
                "SELECT * FROM article WHERE title = ?", [ChristmasArticleGeneratorCommand::ARTICLE_TITLE . " (edizione $year)"]
            );

        return $edition === false ? null : $edition;
    }


    // the topics named after the year's edition, linked to it or not
    private function countTopicsOf(int $year) : int
    {
        $em         = static::getEntityManager();
        $topicTable = $em->getClassMetadata(TopicEntity::class)->getTableName();

        return (int)
            $em->getConnection()->fetchOne(
                "SELECT COUNT(1) FROM $topicTable WHERE forum_id = ? AND topic_title LIKE ?",
                [Forum::ID_COMMENTS, '%' . ChristmasArticleGeneratorCommand::ARTICLE_TITLE . " (edizione $year)%"]
            );
    }


    // the topic is in the comments forum, under the title the editor gives one
    private function assertCommentsTopic(array $edition) : int
    {
        $topicId = (int)$edition['comments_topic_id'];
        $this->assertNotEmpty($topicId, "The article has no comments topic");

        $topic = static::getFactory()->createTopic( static::getEntityManager()->find(TopicEntity::class, $topicId) );
        $this->assertSame( Forum::ID_COMMENTS, $topic->getEntity()->getForumId() );
        $this->assertSame( Topic::buildCommentsTitle($edition['title'], (int)$edition['id']), $topic->getTitle() );

        return $topicId;
    }
    //</editor-fold>
}
