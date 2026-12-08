<?php
namespace App\Tests\Editor;

use App\Entity\Cms\Image as ImageEntity;
use App\Enum\ImageSize;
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


    public function testStructuredDataLeaveOutAPublicationDateStillAhead() : void
    {
        $article        = static::getArticle();
        $publishedAt    = $article->getPublishedAt();

        // live and indexable already: the JSON-LD is there, without the date, which only staggers the homepage and social
        static::mockTime( $publishedAt->modify('-1 hour') );
        $this->assertTrue($article->isUpcoming());
        $arrData = $article->getStructuredData();
        $this->assertNotNull($arrData, "No JSON-LD for an article whose date is still ahead");
        $this->assertArrayNotHasKey('datePublished', $arrData);
        // until its date, the last edit is all there is
        $this->assertSame($article->getUpdatedAt()->format(DATE_ATOM), $arrData['dateModified']);

        static::mockTime( $publishedAt->modify('+1 hour') );
        $this->assertFalse($article->isUpcoming());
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


    public function testNewsSitemapListsTheLastTwoDays() : void
    {
        $article        = static::getArticle();
        $publishedAt    = $article->getPublishedAt();

        static::mockTime( $publishedAt->modify('-1 hour') );
        $this->assertNull(
            static::getArticleCollection()->loadForNewsSitemap()->get( $article->getId() ),
            "Not out yet, in the news sitemap"
        );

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
