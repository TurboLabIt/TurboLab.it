<?php
namespace App\Tests\ZZ_Commands;

use App\Command\ImagesDeleteCommand;
use App\Entity\Cms\Image as ImageEntity;
use App\Enum\ArticleFormat;
use App\Enum\ImageFormat;
use App\Enum\PublishingStatus;
use App\Repository\Cms\ImageRepository;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\ImageEditor;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
use Imagick;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function Symfony\Component\Clock\now;


/**
 * ImagesDelete removes an orphan DELETE_ORPHANS_AFTER_MONTHS after it lost its last article (image.orphaned_at), at its
 * first run after that. Until 2026-11-19 it counted from the image's last change (updated_at), often years older: such
 * an image went at the first run after it lost its last article, so it showed on /immagini/orfane for a few hours at
 * most, instead of the year the page gives its authors to use it again (Zane, 2026-11-19).
 *
 * Each run first dates the images that lost their last article since the previous one and clears the date of the ones
 * back in an article (ImageRepository::updateOrphanedAt()). The images and articles are the test's own; the runs work
 * on the whole table, as on production.
 */
class ImagesDeleteTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-images-delete-';

    /** @var array<int, ImageEditor> */
    private array $arrImages = [];

    /** @var array<int, ArticleEditor> */
    private array $arrArticles = [];

    private array $arrTmpFiles = [];


    public function testAnImageIsDatedWhenItLosesItsLastArticleAndUndatedWhenItIsBackInOne() : void
    {
        $image   = $this->uploadImage();
        $article = $this->createArticleWith($image);

        $this->updateOrphanedAt();
        $this->assertNull($this->getOrphanedAt($image), "An image an article uses has no date");

        $this->deleteArticle($article);
        $this->updateOrphanedAt();
        $orphanedAt = $this->getOrphanedAt($image);
        $this->assertNotNull($orphanedAt, "The image lost its last article: the run must date it");
        $this->assertEqualsWithDelta(now()->getTimestamp(), $orphanedAt->getTimestamp(), 60, "The date must be the run's");

        $this->createArticleWith($image);
        $this->updateOrphanedAt();
        $this->assertNull($this->getOrphanedAt($image), "Back in an article: the run must clear its date");
    }


    public function testAnOrphanGoesAYearAfterItLostItsLastArticleNotAfterItsLastChange() : void
    {
        $months = ImageRepository::DELETE_ORPHANS_AFTER_MONTHS;

        // last changed years ago, an orphan since the previous run: until 2026-11-19, deleted at once
        $orphanedToday  = $this->uploadImage(updatedAt: now('-3 years'), orphanedAt: now('-2 hours'));
        // last changed years ago, an orphan since less than a run: not dated yet
        $notDatedYet    = $this->uploadImage(updatedAt: now('-3 years'));
        // its year is over
        $due            = $this->uploadImage(orphanedAt: now("-$months months -1 day"));

        // Doctrine clears the ID of an entity it deletes
        [$orphanedTodayId, $notDatedYetId, $dueId] = [$orphanedToday->getId(), $notDatedYet->getId(), $due->getId()];

        $output = $this->runImagesDelete();

        $this->assertTrue($this->imageExists($orphanedTodayId),
            "An image orphaned today must stay for its whole year, however old its last change");
        $this->assertTrue($this->imageExists($notDatedYetId), "An image orphaned in the last 3 hours must stay");
        $this->assertFalse($this->imageExists($dueId), "An orphan whose year is over must go");
        $this->assertNotNull($this->getOrphanedAt($notDatedYet), "The run must date the orphans it finds");

        $this->assertMatchesRegularExpression('/^\|\s*' . $dueId . '\s*\|/m', $output, "The run must list the orphan it deleted");
        $this->assertMatchesRegularExpression('/^##\d+## image\(s\) deleted$/m', $output, "The run must count what it deleted");
        // the command's own words only: the progress lines carry the titles of the images
        $this->assertDoesNotMatchRegularExpression('/would be deleted|a real run would|--dry-run is active/', $output,
            "A real run must not word its deletions as a dry run's");
    }


    /**
     * A dry run lists what it would delete, writes nothing, and says so: it used to report "Deleted image(s)" and
     * "##N## images(s) deleted" for images it had left in place. The command runs once per process, as on cron
     */
    public function testADryRunDeletesNothingAndDatesNothing() : void
    {
        $months = ImageRepository::DELETE_ORPHANS_AFTER_MONTHS;

        $notDatedYet    = $this->uploadImage();
        $due            = $this->uploadImage(orphanedAt: now("-$months months -1 day"));

        $output = $this->runImagesDelete(['--dry-run' => true]);

        $this->assertMatchesRegularExpression('/^\|\s*' . $due->getId() . '\s*\|/m', $output,
            "A dry run must list the orphan whose year is over");
        $this->assertTrue($this->imageExists( $due->getId() ), "A dry run must delete nothing");
        $this->assertNull($this->getOrphanedAt($notDatedYet), "A dry run must date nothing");

        $this->assertMatchesRegularExpression('/^##\d+## image\(s\) would be deleted$/m', $output,
            "A dry run must count the images a real run would delete");
        $this->assertDoesNotMatchRegularExpression('/Deleted image|image\(s\) deleted|images\(s\)|new orphan\(s\)/', $output,
            "A dry run must not say it deleted or dated anything");
        $this->assertLessThanOrEqual(2, substr_count($output, '--dry-run is active'),
            "The dry-run note goes at the start, not once per image");
    }


    public function testTheOrphansAreListedByDeletionDate() : void
    {
        $notDatedYet    = $this->uploadImage();
        $recent         = $this->uploadImage(orphanedAt: now('-1 month'));
        $oldest         = $this->uploadImage(orphanedAt: now('-6 months'));

        $arrExpectedIds = [$oldest->getId(), $recent->getId(), $notDatedYet->getId()];
        $arrListedIds   =
            array_map(
                fn(ImageEntity $entity) => $entity->getId(),
                array_values( static::getService(ImageRepository::class)->getOrphans() )
            );

        $this->assertSame($arrExpectedIds, array_values( array_intersect($arrListedIds, $arrExpectedIds) ),
            "The orphans must be listed by deletion date: the oldest date first, the ones not dated yet last");
    }


    #[\Override]
    protected function tearDown() : void
    {
        // the articles first, and their junctions with them
        foreach($this->arrArticles as $article) {
            $article->delete();
        }

        foreach($this->arrImages as $imageId => $image) {

            // ImagesDelete may have deleted it
            if( $this->imageExists($imageId) ) {
                $image->delete();
            }
        }

        foreach($this->arrTmpFiles as $tmpFile) {
            if( file_exists($tmpFile) ) {
                unlink($tmpFile);
            }
        }

        $this->arrArticles = $this->arrImages = $this->arrTmpFiles = [];
        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    /** A new image no article uses, with the dates given written straight to the database (Doctrine would set now) */
    private function uploadImage(?DateTimeImmutable $updatedAt = null, ?DateTimeImmutable $orphanedAt = null) : ImageEditor
    {
        // plasma is random: a new image, with a hash of its own, at every call
        $imagick = new Imagick();
        $imagick->newPseudoImage(800, 500, 'plasma:fractal');
        $imagick->setImageFormat(ImageFormat::PNG->value);

        $tmpFile = $this->arrTmpFiles[] = tempnam(sys_get_temp_dir(), 'tli_images_delete_');
        file_put_contents($tmpFile, $imagick->getImageBlob());

        $image =
            static::getFactory()->createImageEditor()
                ->createFromUploadedFile(
                    new UploadedFile($tmpFile, uniqid(self::FIXTURE_TITLE_PREFIX) . '.png', null, null, true /* test mode */)
                );

        $this->arrImages[ $image->getId() ] = $image;

        $arrDates = array_filter([
            'updated_at'    => $updatedAt?->format('Y-m-d H:i:s'),
            'orphaned_at'   => $orphanedAt?->format('Y-m-d H:i:s')
        ]);

        if( !empty($arrDates) ) {
            static::getEntityManager()->getConnection()->update('image', $arrDates, ['id' => $image->getId()]);
        }

        return $image;
    }


    private function createArticleWith(ImageEditor $image) : ArticleEditor
    {
        $factory = static::getFactory();

        $system  = $factory->createUser()->load(User::ID_SYSTEM);

        $article =
            $factory->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                // not a draft: AuthorTest takes System's latest draft, and would load it while this class deletes it
                ->setPublishingStatus(PublishingStatus::KO)
                ->addAuthor($system)
                ->addImage($image, $system)
                ->save();

        $this->arrArticles[ $article->getId() ] = $article;
        return $article;
    }


    private function deleteArticle(ArticleEditor $article) : void
    {
        $articleId = $article->getId();
        $article->delete();
        unset($this->arrArticles[$articleId]);
    }


    private function updateOrphanedAt() : void { static::getService(ImageRepository::class)->updateOrphanedAt(); }


    /** read from the database: updateOrphanedAt() is a bulk update, the entities in memory don't see it */
    private function getOrphanedAt(ImageEditor $image) : ?DateTimeImmutable
    {
        $orphanedAt =
            static::getEntityManager()->getConnection()
                ->fetchOne('SELECT orphaned_at FROM image WHERE id = ?', [$image->getId()]);

        return empty($orphanedAt) ? null : new DateTimeImmutable($orphanedAt);
    }


    private function imageExists(int $imageId) : bool
    {
        return
            (bool)static::getEntityManager()->getConnection()
                ->fetchOne('SELECT COUNT(*) FROM image WHERE id = ?', [$imageId]);
    }


    private function runImagesDelete(array $arrOptions = []) : string
    {
        $output = new BufferedOutput();
        $result = static::getService(ImagesDeleteCommand::class)->run(new ArrayInput($arrOptions), $output);
        $text   = $output->fetch();

        $this->assertSame(ImagesDeleteCommand::SUCCESS, $result, $text);
        return $text;
    }
    //</editor-fold>
}
