<?php
namespace App\Tests\Forum;

use App\Command\CommentTopicsUpdateCommand;
use App\Enum\ArticleFormat;
use App\Enum\CommentsTopicNeedsUpdate;
use App\Enum\PublishingStatus;
use App\Service\Cms\ArticleEditor;
use App\Service\PhpBB\Topic;
use App\Service\User;
use App\Tests\BaseT;
use Doctrine\DBAL\Connection;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

use function Symfony\Component\Clock\now;


/**
 * CommentTopicsUpdate rewrites the first post of each article's comments topic through the special page
 * comments-topic-update.php, over HTTP, as the cron runs it: no mocks, the forum post really changes
 * (📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/comments.md). From 2025-09 to 2026-11 the request
 * also carried an other-author-ids list, which the page never read
 */
class CommentTopicsUpdateTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-comment-topics-update-';
    private const string SPECIAL_PAGE_PATH    = 'public/special-pages/comments-topic-update.php';

    // phpBB's phpbb_topics_watch.notify_status (public/forum/includes/constants.php)
    private const int NOTIFY_YES  = 0;
    private const int NOTIFY_NO   = 1;

    private ?Topic $topic = null;
    private string $commandOutput = '';


    public function testTheMirrorPostFollowsTheArticle() : void
    {
        $article = $this->createArticleWithItsTopic();
        $topicId = $this->topic?->getId();
        $this->assertSame('Post in preparazione...', $this->getFirstPost($topicId)['post_text']);

        $arrBodies = $this->runTheCommand();

        $arrBody = array_find($arrBodies, fn(array $body) => (int)($body['topic-id'] ?? 0) === $topicId);
        $this->assertNotNull($arrBody, "The command must post the topic of the article\n" . $this->commandOutput);
        $this->assertEqualsCanonicalizing($this->getParametersTheSpecialPageReads(), array_keys($arrBody),
            "The command must send what " . self::SPECIAL_PAGE_PATH . " reads, and nothing else");

        $arrPost = $this->getFirstPost($topicId);
        $expectedTitle = Topic::encodeTextAsTitle( Topic::buildCommentsTitle( $article->getTitle() ) );
        $this->assertSame($expectedTitle, $arrPost['topic_title'], "The topic must take the article's title\n" . $this->commandOutput);
        $this->assertSame($expectedTitle, $arrPost['post_subject']);
        $this->assertSame(User::ID_DEFAULT_ADMIN, (int)$arrPost['poster_id'], "The mirror post is signed by the first author");
        $this->assertStringContainsString($article->getUrl(), $arrPost['post_text'], "The mirror post must link the article");

        $this->assertSame(
            CommentsTopicNeedsUpdate::NO->value,
            (int)$this->getConnection()->fetchOne(
                "SELECT comments_topic_needs_update FROM article WHERE id = ?", [$article->getId()]
            ),
            "Once its topic is updated, the article must leave the queue"
        );
    }


    /**
     * The sync posts as the first author, who then watches the topic. Until 2026-11-29 every sync added one more copy
     * of their watch row (phpbb_topics_watch has no key): 75 rows for System on the newsletter's topic
     */
    public function testTheFirstAuthorWatchesTheTopicWithOneRowWhateverTheSyncs() : void
    {
        $article = $this->createArticleWithItsTopic();
        $topicId = $this->topic?->getId();
        $this->assertSame([], $this->getWatchStatuses(User::ID_DEFAULT_ADMIN, $topicId), "A new topic has no watcher yet");

        foreach([1, 2, 3] as $sync) {

            if( $sync > 1 ) {
                // saved with a new title, as by an author: back in the queue
                $article->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )->save();
            }

            $this->runTheCommand();

            // the topic follows the title: this sync went through submit_post()
            $this->assertSame(
                Topic::encodeTextAsTitle( Topic::buildCommentsTitle( $article->getTitle() ) ),
                $this->getFirstPost($topicId)['topic_title'], "Sync #$sync must rewrite the topic\n" . $this->commandOutput
            );

            $this->assertSame([self::NOTIFY_YES], $this->getWatchStatuses(User::ID_DEFAULT_ADMIN, $topicId),
                "After sync #$sync, the first author must watch the topic, with one row\n" . $this->commandOutput);
        }
    }


    /**
     * EmailBounceManager stops the notifications of an address that bounces by setting its watches to NOTIFY_NO
     * (UserRepository::updateSubscriptions()), until the user views the topic again. A NOTIFY_YES copy added by the
     * sync would start them again
     */
    public function testASyncLeavesAStoppedWatchStopped() : void
    {
        $article = $this->createArticleWithItsTopic();
        $topicId = $this->topic?->getId();

        $this->getConnection()->executeStatement(
            "INSERT INTO " . $this->getWatchTable() . " (topic_id, user_id, notify_status) VALUES (?, ?, ?)",
            [$topicId, User::ID_DEFAULT_ADMIN, self::NOTIFY_NO]
        );

        $this->runTheCommand();

        $this->assertStringContainsString($article->getUrl(), $this->getFirstPost($topicId)['post_text'],
            "The sync must rewrite the mirror post\n" . $this->commandOutput);

        $this->assertSame([self::NOTIFY_NO], $this->getWatchStatuses(User::ID_DEFAULT_ADMIN, $topicId),
            "The sync must leave the author's stopped watch as it is, and add none\n" . $this->commandOutput);
    }


    // published long ago: the topic opens whoever the authors are, and no list of the latest articles shows it
    private function createArticleWithItsTopic() : ArticleEditor
    {
        $factory = static::getFactory();

        $article =
            $factory->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                ->setPublishingStatus(PublishingStatus::PUBLISHED)
                ->setPublishedAt( now('-20 years') )
                ->addAuthor( $factory->createUser()->load(User::ID_DEFAULT_ADMIN) )
                ->addAuthor( $factory->createUser()->load(User::ID_TESTER) )
                ->save();

        // as the editor does: the placeholder topic first, then the save that queues its update
        $article->createCommentsTopicPlaceholder()->save();
        $this->topic = $article->getCommentsTopic();
        $this->assertNotNull($this->topic, "A published article must get its comments topic");

        return $article;
    }


    // the command's own HTTP client, wrapped to keep the body of each request it sends
    private function runTheCommand() : array
    {
        $command = static::getService(CommentTopicsUpdateCommand::class);

        $httpClient = new ReflectionProperty(CommentTopicsUpdateCommand::class, 'httpClient');
        $recorder =
            new class( $httpClient->getValue($command) ) implements HttpClientInterface {

                use DecoratorTrait;

                public array $arrBodies = [];

                #[\Override]
                public function request(string $method, string $url, array $options = []) : ResponseInterface
                {
                    $this->arrBodies[] = $options['body'] ?? [];
                    return $this->client->request($method, $url, $options);
                }
            };

        $httpClient->setValue($command, $recorder);

        $output = new BufferedOutput();
        $result = $command->run(new ArrayInput([]), $output);
        $this->commandOutput = $output->fetch();
        $this->assertSame(CommentTopicsUpdateCommand::SUCCESS, $result, $this->commandOutput);

        return $recorder->arrBodies;
    }


    private function getParametersTheSpecialPageReads() : array
    {
        $source = (string)file_get_contents( (string)static::getProjectFilePath(self::SPECIAL_PAGE_PATH) );
        preg_match_all('/\$_POST\[\s*([\'"])(.+?)\1\s*\]/', $source, $arrMatches);

        $arrParameters = array_values( array_unique($arrMatches[2]) );
        $this->assertNotEmpty($arrParameters, "No \$_POST parameter found in " . self::SPECIAL_PAGE_PATH);

        return $arrParameters;
    }


    private function getFirstPost(?int $topicId) : array
    {
        $forumDb = $_ENV["APP_FORUM_DB_NAME"];

        $arrPost =
            $this->getConnection()->fetchAssociative("
                SELECT t.topic_title, p.post_subject, p.post_text, p.poster_id
                FROM $forumDb.phpbb_topics t
                INNER JOIN $forumDb.phpbb_posts p ON p.post_id = t.topic_first_post_id
                WHERE t.topic_id = ?", [$topicId]
            );

        $this->assertIsArray($arrPost, "Topic $topicId or its first post is missing");
        return $arrPost;
    }


    // one notify_status per row: the table has no key, so a copy shows as a second value
    private function getWatchStatuses(int $userId, ?int $topicId) : array
    {
        return
            array_map(intval(...),
                $this->getConnection()->fetchFirstColumn(
                    "SELECT notify_status FROM " . $this->getWatchTable() . " WHERE user_id = ? AND topic_id = ?",
                    [$userId, $topicId]
                )
            );
    }


    private function getWatchTable() : string { return $_ENV["APP_FORUM_DB_NAME"] . '.phpbb_topics_watch'; }


    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }


    #[\Override]
    protected function tearDown() : void
    {
        $this->topic?->delete();
        $this->topic = null;

        // the junctions (article_author) go by ON DELETE CASCADE; a run stopped half-way is swept by title
        $this->getConnection()->executeStatement("DELETE FROM article WHERE title LIKE ?", [self::FIXTURE_TITLE_PREFIX . '%']);

        parent::tearDown();
    }
}
