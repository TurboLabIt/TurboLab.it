<?php
namespace App\Service\Cms;

use App\Enum\PublishingStatus;
use App\Service\Factory;
use App\Service\Mailer;
use App\ServiceCollection\Cms\ArticleCollection;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;


class ArticlePlanner
{
    protected ?ArticleCollection $articles = null;


    // the time comes from the clock, not from PHP: the tests set it (tests/Editor/ArticlePlannerTest.php)
    public function __construct(protected Factory $factory, protected Mailer $mailer, protected ClockInterface $clock) {}


    // $publishingStatus is the value the editor's status menu sent: the Sentinel checks it against the menu it offered
    // this user, then it becomes a status (an urgent publication comes as PUBLISHED, with $publishUrgently)
    public function setPublishingStatus(ArticleEditor $article, int $publishingStatus, bool $publishUrgently) : static
    {
        $sentinel = $this->factory->createArticleSentinel($article);
        $sentinel->enforceCanSetPublishingStatusTo($publishingStatus);

        $status         = PublishingStatus::fromInput($publishingStatus);
        $publishedAt    = $article->getPublishedAt();

        //
        if(
            !empty($publishedAt) && $publishedAt > $this->clock->now() &&
            in_array($status, PublishingStatus::VISIBLE, true)
        ) {
            return $this->publishOnDate($article, $publishedAt);
        }

        //
        if( !empty($publishedAt) && $publishedAt < $this->clock->now()->modify('today midnight') ) {
            $article->setPublishedAt(null);
        }


        // 📰 news special handling
        if( $article->isNews() ) {

            // this is an "urgent" news publication
            if( $status === PublishingStatus::PUBLISHED && $publishUrgently ) {
                return $this->publishOnDate($article, $this->clock->now());
            }

            // this is a "regular" news publication
            if( $status === PublishingStatus::PUBLISHED ) {
                return $this->publishOnDate($article, $this->findNewsPacedDate($article));
            }

            // this is a staff member marking the news as "done" --> override and publish (no review)
            if(
                $sentinel->getCurrentUser()->isEditor() &&
                $status === PublishingStatus::READY_FOR_REVIEW
            ) {
                return $this->publishOnDate($article, $this->findNewsPacedDate($article));
            }
        }

        //
        if( $status !== PublishingStatus::PUBLISHED ) {

            $article->setPublishingStatus($status);
            return $this;
        }

        //
        if($publishUrgently) {
            return $this->publishNextBusinessDay($article);
        }

        return $this->publishScheduled($article);
    }


    protected function publishOnDate(ArticleEditor $article, DateTimeImmutable $publishingDate) : static
    {
        $article
            ->setPublishingStatus(PublishingStatus::PUBLISHED)
            ->setPublishedAt($publishingDate);

        $this->mailer->buildArticlePublished($article, $this->factory->getCurrentUser() );

        return $this;
    }


    public function getMailer() : Mailer { return $this->mailer; }


    protected function findNewsPacedDate(ArticleEditor $article) : DateTimeImmutable
    {
        $now = $this->clock->now();

        // Target day's 06:30. Past today's 21:30 → target tomorrow.
        $dayStart = $now->setTime(6, 30);
        if( $now > $now->setTime(21, 30) ) {
            $dayStart = $dayStart->modify('+1 day');
        }

        // Unlimited forward search: everything scheduled from the target day's 06:30 onward
        $upcomingNews = $article->getRepository()->findAllNewsScheduledFrom($dayStart, $article->getId());

        // No news in the queue → first news at 06:30 (or now if past 06:30)
        if( empty($upcomingNews) ) {
            return $now > $dayStart ? $now : $dayStart;
        }

        $latest          = array_first($upcomingNews);
        $lastPublishedAt = $latest->getPublishedAt();

        // Second news of the day goes at 08:05 (fixed)
        if( $lastPublishedAt->format('H:i') === '06:30' ) {
            $nextSlot = $lastPublishedAt->setTime(8, 5);

        } else {
            // 1 hour + 15 minutes per upcoming news already scheduled on the same day as the
            // latest (queue-depth slowdown, reset per calendar day)
            $latestYmd       = $lastPublishedAt->format('Y-m-d');
            $sameDayCount    = count(array_filter(
                $upcomingNews,
                fn($n) => $n->getPublishedAt()->format('Y-m-d') === $latestYmd
            ));

            $gapMinutes = 60 + ($sameDayCount * 15);
            $nextSlot   = $lastPublishedAt->modify("+{$gapMinutes} minutes");
        }

        // Past the slot's own day 21:30 → roll to next day 06:30
        $slotDayEnd = $nextSlot->setTime(21, 30);
        if( $nextSlot > $slotDayEnd ) {
            $nextSlot = $nextSlot->modify('+1 day')->setTime(6, 30);
        }

        // Gap landed before the day's 06:30 (e.g. +3h from 22:00 → 01:00 next day) → lift to 06:30
        $slotDayStart = $nextSlot->setTime(6, 30);
        if( $nextSlot < $slotDayStart ) {
            $nextSlot = $slotDayStart;
        }

        // Slot is in the past → publish now
        if( $nextSlot < $now ) {
            return $now;
        }

        return $nextSlot;
    }


    protected function publishScheduled(ArticleEditor $article) : static
    {
        $publishingDate = $this->findPublishingDate();
        return $this->publishOnDate($article, $publishingDate);
    }


    protected function findPublishingDate() : DateTimeImmutable
    {
        $publishingDate = $this->clock->now();
        if( (int)$publishingDate->format('H') > 12 ) {
            $publishingDate = $publishingDate->modify('tomorrow midnight');
        }

        while(true) {

            if( $this->isDateUsableForNewPublishing($publishingDate) ) {
                break;
            }

            $publishingDate = $publishingDate->modify('+1 day')->setTime(0, 0);
        }

        return $publishingDate;
    }


    protected function getScheduledArticlesCollection() : ArticleCollection
    {
        if( !empty($this->articles) ) {
            return $this->articles;
        }

        return $this->articles = $this->factory->createArticleCollection()->loadForScheduling();
    }


    protected function isDateUsableForNewPublishing(DateTimeImmutable $candidate) : bool
    {
        if( !$this->isBusinessDay($candidate) ) {
            return false;
        }

        $candidateYmd = $candidate->format('Y-m-d');

        $articles = $this->getScheduledArticlesCollection();

        $existingArticle =
            $articles->getFilteredData( fn(Article $article) => $article->getPublishedAt()->format('Y-m-d') === $candidateYmd);

        return empty($existingArticle);
    }


    // public: the Christmas article says when the articles start again after the holidays (ChristmasArticleGenerator)
    public function isBusinessDay(DateTimeImmutable $date) : bool
    {
        // saturday and sunday are NOT business days for TLI
        if( in_array($date->format('w'),  [6, 0]) ) {
            return false;
        }

        $easter =
            DateTimeImmutable::createFromTimestamp( easter_date( (int)$date->format('Y') ) )
                ->setTimezone(new DateTimeZone('Europe/Rome'));
        $easterMonday = $easter->modify('next monday');

        return
            !in_array($date->format('m-d'), [
                '01-01', '01-06',
                $easter->format('m-d'), $easterMonday->format('m-d'),
                '04-25', '05-01', '06-02',
                '08-15',
                '10-04',
                '11-01',
                '12-08', '12-25', '12-26',
                // not public holidays, but no articles on Christmas Eve and New Year's Eve either
                '12-24', '12-31'
            ]);
    }


    protected function publishNextBusinessDay(ArticleEditor $article) : static
    {
        $articles = $this->getScheduledArticlesCollection();
        $now = $this->clock->now();

        $arrArticlesOfEarlierToday =
            $articles->getFilteredData( fn(Article $article) =>
                $article->getPublishedAt()->format('Y-m-d') === $now->format('Y-m-d') &&
                $article->getPublishedAt() < $now
            );

        $arrArticlesOfLaterToday =
            $articles->getFilteredData( fn(Article $article) =>
                $article->getPublishedAt()->format('Y-m-d') === $now->format('Y-m-d') &&
                $article->getPublishedAt() > $now
            );


        if( (int)$now->format('H') < 12 && empty($arrArticlesOfEarlierToday) && empty($arrArticlesOfLaterToday) ) {

            $this->publishOnDate($article, $this->clock->now());
            return $this;
        }

        // it's unusual for an article to be published later today. It there is, it could be important
        // --> skipped working on $arrArticlesOfLaterToday

        $publishingDate = $this->clock->now()->modify('tomorrow midnight');

        while(true) {

            if( $this->isBusinessDay($publishingDate) ) {
                break;
            }

            $publishingDate = $publishingDate->modify('+1 day');
        }

        $this->publishOnDate($article, $publishingDate);

        $arrArticlesToShift =
            $articles->getFilteredData( fn(Article $article) => $article->getPublishedAt()->format('Y-m-d') === $publishingDate->format('Y-m-d'));

        foreach($arrArticlesToShift as $articleToShift) {

            $publishingDate = $this->findPublishingDate();
            $this->factory->createArticleEditor( $articleToShift->getEntity() )
                ->setPublishedAt($publishingDate);

            $this->articles = null;
        }

        return $this;
    }
}
