<?php
namespace App\Tests\ZZ_Commands;

use App\Command\ChristmasArticleGeneratorCommand;
use App\Entity\PhpBB\Forum;
use App\Entity\PhpBB\Topic as TopicEntity;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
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
        // out on Sunday the 23rd, the last day of its week
        yield '2029, on Tuesday'                            => [2029, 'lunedì 24 dicembre'];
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
        $author = static::getUser(User::ID_DEFAULT_ADMIN);

        $article =
            static::getFactory()->createArticleEditor()
                ->setTitle( ChristmasArticleGeneratorCommand::ARTICLE_TITLE . " (edizione $year)" )
                ->addAuthor($author)
                ->addTag( static::getTag(Tag::ID_TURBOLAB_IT), $author )
                ->setFormat(ArticleFormat::ARTICLE)
                ->setBody("<p>Nel corso del $year, TurboLab.it ha proposto...</p>")
                ->setPublishedAt( new DateTimeImmutable("$year-12-23 00:00:00") )
                ->setPublishingStatus(PublishingStatus::PUBLISHED)
                ->save();

        $this->arrArticlesToUnindex[] = $article->getEntity();
        $this->assertNull( $article->getCommentsTopic() );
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
