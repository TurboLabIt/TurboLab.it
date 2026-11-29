<?php
namespace App\Tests\Forum;

use App\Entity\PhpBB\Forum;
use App\Tests\BaseT;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;


/**
 * The comments under an article come from the /ajax/commenti/{topicId} special page, through nginx. A phpBB post_time
 * is a Unix timestamp, and a date built from one is in UTC until it's converted: the page printed every comment
 * older than a day 1-2 hours early
 */
class CommentsDateTest extends BaseT
{
    public function testAnOlderCommentShowsItalianTime() : void
    {
        // older than the two days that friendlyDate() writes as "N ore fa" or "ieri alle": the page prints date and time
        $arrComment =
            static::getEntityManager()->getConnection()->fetchAssociative("
                SELECT posts.topic_id, posts.post_id, posts.post_time
                FROM " . $_ENV['APP_FORUM_DB_NAME'] . ".phpbb_posts AS posts
                INNER JOIN " . $_ENV['APP_FORUM_DB_NAME'] . ".phpbb_topics AS topics ON topics.topic_id = posts.topic_id
                WHERE
                    posts.forum_id = :forumId AND posts.post_id != topics.topic_first_post_id AND
                    posts.post_visibility = 1 AND posts.sfs_reported = 0 AND
                    topics.topic_visibility = 1 AND topics.topic_delete_time = 0 AND
                    posts.post_time < UNIX_TIMESTAMP() - 3 * 86400
                ORDER BY posts.post_time DESC
                LIMIT 1
            ", ['forumId' => Forum::ID_COMMENTS]);

        $this->assertIsArray($arrComment, 'No comment older than three days in the comments forum');

        $html =
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 10])
                ->request('GET', $this->generateUrl() . 'ajax/commenti/' . $arrComment['topic_id'])
                ->getContent();

        $printedDate =
            new Crawler($html)
                ->filter('a[href="/forum/posting.php?mode=quote&p=' . $arrComment['post_id'] . '"]')
                ->closest('.post')
                ->filter('.tli-comment-date')
                ->text();

        $postDate =
            DateTimeImmutable::createFromTimestamp( (int)$arrComment['post_time'] )
                ->setTimezone( new DateTimeZone('Europe/Rome') );

        $this->assertSame( $postDate->format('d/m/Y') . ', ' . $postDate->format('H:i'), $printedDate );
    }
}
