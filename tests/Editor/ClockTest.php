<?php
namespace App\Tests\Editor;

use App\Entity\Cms\Article as ArticleEntity;
use App\Entity\Cms\Image as ImageEntity;
use App\Enum\ArticleFormat;
use App\Enum\ImageSize;
use App\Enum\PublishingStatus;
use App\Repository\Cms\ImageRepository;
use App\Tests\BaseT;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;


/**
 * What the services decide from "now" reads Symfony's clock, as ArticlePlanner does: a test moves it
 * (ClockSensitiveTrait::mockTime(), restored after each test) and the decision follows. Each case sets the clock around
 * a date the data already has (ID_QUALITY_TEST, published years ago), so it means the same whatever day it runs, and
 * nothing is saved. A query that compares with MySQL's own clock (CURRENT_TIMESTAMP(): the listings leave out what
 * isn't out yet) doesn't follow it
 */
class ClockTest extends BaseT
{
    use ClockSensitiveTrait;


    public function testStructuredDataWaitsForThePublicationDate() : void
    {
        $article        = static::getArticle();
        $publishedAt    = $article->getPublishedAt();

        static::mockTime( $publishedAt->modify('-1 hour') );
        $this->assertNull($article->getStructuredData(), "JSON-LD for an article that isn't out yet");

        static::mockTime( $publishedAt->modify('+1 hour') );
        $this->assertSame($publishedAt->format(DATE_ATOM), static::getArticle()->getStructuredData()['datePublished'] ?? null);
    }


    /** [the clock, from the publication date; the label] */
    public static function recencyLabelProvider() : iterable
    {
        yield 'out in 2 hours'  => ['-2 hours', 'Uscirà FRA POCO!'];
        yield 'out in 2 days'   => ['-2 days',  'Uscirà fra pochi giorni'];
        yield 'out in 10 days'  => ['-10 days', 'Uscirà prossimamente'];
        yield 'out 2 hours ago' => ['+2 hours', 'Uscito OGGI!'];
        yield 'out 2 days ago'  => ['+2 days',  'Uscito di recente'];
        yield 'out 10 days ago' => ['+10 days', null];
    }


    #[DataProvider('recencyLabelProvider')]
    public function testRecencyLabelCountsFromTheClock(string $clockFromPublication, ?string $expectedLabel) : void
    {
        $article = static::getArticle();

        static::mockTime( $article->getPublishedAt()->modify($clockFromPublication) );
        $this->assertSame($expectedLabel, $article->getPublishedAtRecencyLabel());
    }


    public function testTitleShowsAnUpdateOfTheLastTwoMonths() : void
    {
        $article    = static::getArticle();
        $updatedAt  = $article->getUpdatedAt();

        static::mockTime( $updatedAt->modify('+1 month') );
        $this->assertStringStartsWith($article->getTitle() . ' (aggiornato: ', $article->getTitleWithFreshUpdatedAt());

        static::mockTime( $updatedAt->modify('+3 months') );
        $this->assertSame($article->getTitle(), $article->getTitleWithFreshUpdatedAt());
    }


    /** [the last edit, from the publication date; the title] */
    public static function updateAfterPublishingProvider() : iterable
    {
        yield 'edited the evening before, then scheduled'   => ['-9 hours',     'Notizia'];
        yield 'the save that published it'                  => ['+1 second',    'Notizia'];
        yield 'edited within the minute'                    => ['+60 seconds',  'Notizia'];
        yield 'edited a minute later'                       => ['+61 seconds',  'Notizia (aggiornato: 11 marzo 2036, ore 06:31)'];
        yield 'edited two hours later'                      => ['+2 hours',     'Notizia (aggiornato: 11 marzo 2036, ore 08:30)'];
    }


    // a news scheduled by the planner comes out hours after its last edit: until 2026-12-02 its title announced that
    // edit as an update, older than the news itself ("aggiornato: 1 dicembre 2026, ore 21:17" on a news of the 2nd)
    #[DataProvider('updateAfterPublishingProvider')]
    public function testTitleAnnouncesOnlyAnUpdateAfterThePublication(string $updatedFromPublication, string $expectedTitle) : void
    {
        $publishedAt = new DateTimeImmutable('2036-03-11 06:30:00');

        $article =
            static::getFactory()->createArticle(
                new ArticleEntity()
                    ->setTitle('Notizia')
                    ->setFormat(ArticleFormat::NEWS)
                    ->setPublishingStatus(PublishingStatus::PUBLISHED)
                    ->setPublishedAt($publishedAt)
                    ->setUpdatedAt( $publishedAt->modify($updatedFromPublication) )
            );

        static::mockTime( $publishedAt->modify('+3 hours') );
        $this->assertSame($expectedTitle, $article->getTitleWithFreshUpdatedAt());
    }


    public function testNewsSitemapListsTheLastTwoDays() : void
    {
        $article        = static::getArticle();
        $publishedAt    = $article->getPublishedAt();

        static::mockTime( $publishedAt->modify('+1 hour') );
        $this->assertNotNull(
            static::getArticleCollection()->loadForNewsSitemap()->get( $article->getId() ),
            "Published an hour ago, not in the news sitemap"
        );

        static::mockTime( $publishedAt->modify('+3 days') );
        $this->assertNull( static::getArticleCollection()->loadForNewsSitemap()->get( $article->getId() ) );
    }


    public function testAnOrphanNotDatedYetCountsItsMonthsFromNow() : void
    {
        $now    = new DateTimeImmutable('2036-03-11 10:17:00');
        $image  = static::getFactory()->createImage( new ImageEntity() );

        static::mockTime($now);

        $this->assertNull( $image->getEntity()->getOrphanedAt() );
        $this->assertSame(
            $now->modify('+' . ImageRepository::DELETE_ORPHANS_AFTER_MONTHS . ' months')->format(DATE_ATOM),
            $image->getOrphanDeletionDate()->format(DATE_ATOM)
        );
    }


    public function testImageUrlBustsTheBrowserCacheForAYearAfterAnEdit() : void
    {
        $imageId =
            static::getEntityManager()->getConnection()->fetchOne(
                'SELECT id FROM image WHERE updated_at > created_at ORDER BY id LIMIT 1'
            ) ?: $this->markTestSkipped('No image edited after its upload in this database');

        $image      = static::getFactory()->createImage()->load( (int)$imageId );
        $updatedAt  = $image->getEntity()->getUpdatedAt();
        $buster     = 'v=' . $updatedAt->getTimestamp();

        static::mockTime( $updatedAt->modify('+1 month') );
        $this->assertStringContainsString($buster, $image->getUrl(ImageSize::REG));

        static::mockTime( $updatedAt->modify('+13 months') );
        $this->assertStringNotContainsString($buster, $image->getUrl(ImageSize::REG));
    }
}
