<?php
namespace App\Tests\Forum;

use App\Entity\PhpBB\Forum;
use App\Entity\PhpBB\Post as PostEntity;
use App\Entity\PhpBB\Topic as TopicEntity;
use App\Service\PhpBB\Topic;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Response;

use function Symfony\Component\Clock\now;


/**
 * phpBB writes post_delete_time and topic_delete_time at every visibility change, approval included: a post that came
 * out of the moderation queue, as a new user's first ones do, is approved and has that date. Our queries also asked
 * for a delete_time of 0, so the green bug answered "Il post non esiste", /statistiche didn't count the post, and a
 * topic deleted and then restored lost its comments. The visibility alone tells what is deleted.
 *
 * The topic and its reply are made here, and deleted in tearDown().
 */
class ModeratedPostVisibilityTest extends BaseT
{
    // phpBB's item visibility (public/forum/includes/constants.php)
    private const int ITEM_DELETED = 2;

    // far from every real post: the figures of this day are the reply's only
    private const string REPLY_DAY = '2036-03-10';

    private ?Topic $topic   = null;
    private int $replyId    = 0;


    public function testAnApprovedPostIsFoundAndCounted() : void
    {
        $this->createTopicWithAReply();
        $this->setReplyVisibility(TopicEntity::ITEM_APPROVED);

        $this->assertSame($this->replyId, $this->findReply()?->getId(), "An approved post must be found, whatever its delete_time");
        $this->assertSame([self::REPLY_DAY => 1], $this->countPostsOfTheDay());
        $this->assertSame([User::ID_TESTER], $this->findPostersOfTheDay());
    }


    public function testADeletedPostIsNeitherFoundNorCounted() : void
    {
        $this->createTopicWithAReply();
        $this->setReplyVisibility(self::ITEM_DELETED);

        $this->assertNull($this->findReply());
        $this->assertSame([], $this->countPostsOfTheDay());
        $this->assertSame([], $this->findPostersOfTheDay());
    }


    public function testARestoredTopicShowsItsComments() : void
    {
        $this->createTopicWithAReply();
        $this->setReplyVisibility(TopicEntity::ITEM_APPROVED);
        $this->setTopicVisibility(TopicEntity::ITEM_APPROVED);

        $this->assertNotNull($this->findTopic(), "An approved topic must be found, whatever its delete_time");

        $response = $this->fetchComments();
        $this->assertSame(Response::HTTP_OK, $response['status'], $response['body']);
        $this->assertStringContainsString('mode=quote&p=' . $this->replyId . '"', $response['body']);
    }


    public function testADeletedTopicDoesNot() : void
    {
        $this->createTopicWithAReply();
        $this->setTopicVisibility(self::ITEM_DELETED);

        $this->assertNull($this->findTopic());

        $response = $this->fetchComments();
        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response['status']);
        $this->assertStringContainsString('non trovato', $response['body']);
    }


    #[\Override]
    protected function tearDown() : void
    {
        $this->topic?->delete();
        $this->topic = null;
        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    private function createTopicWithAReply() : void
    {
        $topicEntity =
            static::getEntityManager()->getRepository(TopicEntity::class)
                ->insertNewRow( uniqid('tli-test-moderated-post-'), 'Post di prova', Forum::ID_COMMENTS );

        $this->topic = static::getFactory()->createTopic($topicEntity);

        // post_postcount = 0: deleting the topic must not lower the tester's post count
        $connection = static::getEntityManager()->getConnection();
        $connection->executeStatement(
            "INSERT INTO " . $this->getForumTable('posts') . " SET
                topic_id = :topicId, forum_id = :forumId, poster_id = :posterId, poster_ip = '127.0.0.1',
                post_time = :postTime, post_subject = 'Re: prova', post_text = 'Risposta di prova', post_postcount = 0", [
                    'topicId'   => $this->topic->getId(),
                    'forumId'   => Forum::ID_COMMENTS,
                    'posterId'  => User::ID_TESTER,
                    'postTime'  => $this->getReplyDate()->getTimestamp()
                ]
        );

        $this->replyId = (int)$connection->lastInsertId();
    }


    // what phpBB's set_post_visibility() writes, whatever the new visibility is
    private function setReplyVisibility(int $visibility) : void
    {
        static::getEntityManager()->getConnection()->update($this->getForumTable('posts'), [
            'post_visibility'   => $visibility,
            'post_delete_time'  => now()->getTimestamp(),
            'post_delete_user'  => User::ID_DEFAULT_ADMIN
        ], ['post_id' => $this->replyId]);
    }


    // the same, by set_topic_visibility()
    private function setTopicVisibility(int $visibility) : void
    {
        static::getEntityManager()->getConnection()->update($this->getForumTable('topics'), [
            'topic_visibility'  => $visibility,
            'topic_delete_time' => now()->getTimestamp(),
            'topic_delete_user' => User::ID_DEFAULT_ADMIN
        ], ['topic_id' => $this->topic->getId()]);
    }


    private function getForumTable(string $name) : string { return $_ENV['APP_FORUM_DB_NAME'] . ".phpbb_$name"; }

    private function getReplyDate() : DateTimeImmutable { return new DateTimeImmutable(self::REPLY_DAY . ' 12:00:00'); }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🔎 what the site sees ***">
    // as Issue::createFromForumPostId() looks for it
    private function findReply() : ?PostEntity
    {
        return static::getEntityManager()->getRepository(PostEntity::class)->getOneById($this->replyId) ?: null;
    }


    private function findTopic() : ?TopicEntity
    {
        return static::getEntityManager()->getRepository(TopicEntity::class)->getOneById( $this->topic->getId() ) ?: null;
    }


    private function countPostsOfTheDay() : array
    {
        $day = $this->getReplyDate()->setTime(0, 0);
        return static::getEntityManager()->getRepository(PostEntity::class)->getPostsByDay($day, $day);
    }


    private function findPostersOfTheDay() : array
    {
        $day = $this->getReplyDate()->setTime(0, 0);
        return array_column( static::getEntityManager()->getRepository(PostEntity::class)->getTopPosters($day, $day), 'userId' );
    }


    private function fetchComments() : array
    {
        $response =
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 10])
                ->request('GET', $this->generateUrl() . 'ajax/commenti/' . $this->topic->getId());

        return ['status' => $response->getStatusCode(), 'body' => $response->getContent(false)];
    }
    //</editor-fold>
}
