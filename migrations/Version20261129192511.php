<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;


final class Version20261129192511 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'phpbb_topics_watch: one row per user and topic, without the copies the comments-topic sync added at every run';
    }

    /**
     * Until 2026-11-29 comments-topic-update.php told submit_post() that the author didn't watch the topic yet, so
     * every sync of an article added one more copy of their watch row: the table has no key to refuse it. phpBB
     * de-duplicates the recipients, so nobody got a notification twice.
     *
     * Each duplicated pair becomes one row, in the migration's transaction. When the copies disagree, NOTIFY_NO (1)
     * wins: phpBB inserts a watch as NOTIFY_YES and changes all of a user's copies at once (NOTIFY_NO once it has
     * notified them, or when EmailBounceManager stops an address that bounces; NOTIFY_YES at their next visit), so the
     * odd ones out are always the newest copies, added by a sync after the others were set to NOTIFY_NO: without them
     * the row would be NOTIFY_NO. phpBB's own merge (phpbb_update_rows_avoiding_duplicates_notify_status()) lets
     * NOTIFY_YES win, but it merges the watches of two topics, each set for a reason. A second run finds no pair and
     * changes nothing.
     *
     * phpBB's table, so raw SQL: doctrine.yaml's schema filter only keeps phpbb_* out of Doctrine's own schema. The
     * app's MySQL user may write the forum database (scripts/deploy_moment_030.sh grants it, before the migrations).
     * A TEMPORARY table, unlike other DDL, doesn't commit the transaction
     */
    #[\Override]
    public function up(Schema $schema): void
    {
        $table = $this->getWatchTable();

        $this->addSql("
            CREATE TEMPORARY TABLE tli_topics_watch_kept AS
                SELECT topic_id, user_id, MAX(notify_status) AS notify_status
                FROM $table
                GROUP BY topic_id, user_id
                HAVING COUNT(*) > 1
        ");

        $this->addSql("
            DELETE watched FROM $table AS watched
            INNER JOIN tli_topics_watch_kept AS kept ON kept.topic_id = watched.topic_id AND kept.user_id = watched.user_id
        ");

        $this->addSql("
            INSERT INTO $table (topic_id, user_id, notify_status)
                SELECT topic_id, user_id, notify_status FROM tli_topics_watch_kept
        ");

        $this->addSql('DROP TEMPORARY TABLE tli_topics_watch_kept');
    }


    #[\Override]
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            "The copies removed from phpbb_topics_watch weren't kept, so they can't be put back (phpBB never needed them)"
        );
    }


    // the same database TLINamingStrategy maps the phpBB entities to
    private function getWatchTable() : string
    {
        $forumDb = (string)($_ENV['APP_FORUM_DB_NAME'] ?? '');
        $this->abortIf($forumDb === '', 'APP_FORUM_DB_NAME is not set: the forum database is unknown');

        return "$forumDb.phpbb_topics_watch";
    }
}
