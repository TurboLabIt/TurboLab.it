<?php
namespace App\Tests\ZZ_Commands;

use App\Command\ImagesToArticlesCommand;
use App\Enum\ArticleFormat;
use App\Enum\ImageFormat;
use App\Enum\ImageSize;
use App\Repository\Cms\ImageRepository;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\ImageEditor;
use App\Service\User;
use App\Tests\BaseT;
use Imagick;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function Symfony\Component\Clock\now;


/**
 * ImagesToArticles attaches each image to the articles whose text uses it (an article_image junction: the image shows
 * in the article's gallery), and deletes the junction of an image the text no longer uses once neither the junction nor
 * the article changed in ImageRepository::ORPHANS_AFTER_MONTHS. The fixture article needs both: its text uses an image
 * it has no junction for, and it has an old junction to an image its text doesn't use. Its text also shows an image
 * deleted since, as over a hundred old TLI1 texts do (readers see the 404 image): the run lists it with its article,
 * where it used to collect them and print nothing.
 *
 * A dry run writes nothing and says what a real run would do: it used to report "Deleted junction(s)" and "Created
 * junction(s)" for junctions it hadn't touched, and it left them scheduled on the entity manager, for whatever flushed
 * it next to write. A run reads the whole table, as on production: about 20 seconds, so a dry run only (it fails as
 * well if the guard that keeps a dry run from writing is turned around). ImagesToArticles runs in this class only: a
 * command locks itself while it runs, and the same command in another ParaTest worker would fail
 */
class ImagesToArticlesTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-images-to-articles-';

    private ?ArticleEditor $article = null;

    /** @var array<int, ImageEditor> */
    private array $arrImages = [];

    private array $arrTmpFiles = [];

    private ?int $missingImageId = null;


    public function testADryRunListsWhatItWouldDoAndWritesNothing() : void
    {
        [$usedImage, $unusedImage] = $this->createFixtures();

        $output = $this->runImagesToArticles(['--dry-run' => true]);

        // nothing left for a later flush to write, either
        static::getEntityManager()->flush();
        $this->assertFalse($this->junctionExists($usedImage), "A dry run must create no junction");
        $this->assertTrue($this->junctionExists($unusedImage), "A dry run must delete no junction");

        $this->assertListed($output, 'Junction(s) a real run would delete...', 'junction(s) would be deleted', $unusedImage);
        $this->assertListed($output, 'Junction(s) a real run would create...', 'junction(s) would be created', $usedImage);

        $this->assertDoesNotMatchRegularExpression(
            '/Deleted junction|Created junction|junction\(s\) (deleted|created)$/m', $output,
            "A dry run must not say it deleted or created anything"
        );

        $this->assertDoesNotMatchRegularExpression('/\w+s\(s\)/', $output, 'A plural with "(s)" after its "s": "images(s)"');

        // the same in a real run: nothing writes or fixes them, they are only listed
        $title = "Image(s) the articles show and the database no longer has (readers see the 404 image)...";
        $this->assertMatchesRegularExpression('/^⚠️ ' . preg_quote($title, '/') . '$/m', $output, "Missing title: $title");

        $countLine = '/^##\d+## missing image\(s\) in ##\d+## article\(s\)$/m';
        $this->assertMatchesRegularExpression($countLine, $output, "Missing count of the missing images");

        preg_match($countLine, $output, $arrMatches, PREG_OFFSET_CAPTURE);
        $report = substr( $output, strpos($output, $title), $arrMatches[0][1] - strpos($output, $title) );

        $row =
            '/^\|\s*' . $this->article->getId() . '\s*\|\s*' . preg_quote($this->article->getShortUrl(), '/') . '\s*\|\s*' .
            $this->missingImageId . '\s*\|$/m';

        $this->assertMatchesRegularExpression($row, $report, "The fixture article and its missing image must be listed");
    }


    #[\Override]
    protected function tearDown() : void
    {
        // its junctions go with it
        $this->article?->delete();

        foreach($this->arrImages as $image) {
            $image->delete();
        }

        foreach($this->arrTmpFiles as $tmpFile) {
            if( file_exists($tmpFile) ) {
                unlink($tmpFile);
            }
        }

        $this->article = $this->missingImageId = null;
        $this->arrImages = $this->arrTmpFiles = [];
        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    /**
     * An article whose text uses an image it has no junction for, and with a junction to an image its text doesn't
     * use, both it and the junction last changed ORPHANS_AFTER_MONTHS + 1 months ago: written to the database straight,
     * since Doctrine would set now. Its text also shows an image that was deleted ($this->missingImageId)
     *
     * @return array{0: ImageEditor, 1: ImageEditor} the image the text uses, the one it doesn't
     */
    private function createFixtures() : array
    {
        $usedImage      = $this->uploadImage();
        $unusedImage    = $this->uploadImage();

        $missingImage           = $this->uploadImage();
        $this->missingImageId   = $missingImage->getId();
        unset($this->arrImages[$this->missingImageId]);
        $missingImage->delete();

        $factory = static::getFactory();
        $system  = $factory->createUser()->load(User::ID_SYSTEM);

        $this->article =
            $factory->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                ->addAuthor($system)
                ->addImage($unusedImage, $system)
                ->save();

        $longAgo    = now('-' . (ImageRepository::ORPHANS_AFTER_MONTHS + 1) . ' months')->format('Y-m-d H:i:s');
        $connection = static::getEntityManager()->getConnection();

        $connection->update('article', [
            'body'          =>
                '<p><img src="==###immagine::id::' . $usedImage->getId() . '###=="></p>' .
                '<p><img src="==###immagine::id::' . $this->missingImageId . '###=="></p>',
            'updated_at'    => $longAgo
        ], ['id' => $this->article->getId()]);

        $connection->update('article_image', ['updated_at' => $longAgo], [
            'article_id' => $this->article->getId(), 'image_id' => $unusedImage->getId()
        ]);

        // the command must read them from the database, as a new process does on cron: the entities in memory don't
        // have what was just written
        static::getEntityManager()->clear();
        $this->article = $factory->createArticleEditor()->load( $this->article->getId() );
        foreach($this->arrImages as $imageId => $image) {
            $this->arrImages[$imageId] = $factory->createImageEditor()->load($imageId);
        }

        [$usedImage, $unusedImage] = [$this->arrImages[ $usedImage->getId() ], $this->arrImages[ $unusedImage->getId() ]];

        $this->assertFalse($this->junctionExists($usedImage), "Fixture: the image the text uses has no junction yet");
        $this->assertTrue($this->junctionExists($unusedImage), "Fixture: the image the text doesn't use has one");

        return [$usedImage, $unusedImage];
    }


    private function uploadImage() : ImageEditor
    {
        // plasma is random: a new image, with a hash of its own, at every call
        $imagick = new Imagick();
        $imagick->newPseudoImage(64, 64, 'plasma:fractal');
        $imagick->setImageFormat(ImageFormat::PNG->value);

        $tmpFile = $this->arrTmpFiles[] = tempnam(sys_get_temp_dir(), 'tli_images_to_articles_');
        file_put_contents($tmpFile, $imagick->getImageBlob());

        $image =
            static::getFactory()->createImageEditor()
                ->createFromUploadedFile(
                    new UploadedFile($tmpFile, uniqid(self::FIXTURE_TITLE_PREFIX) . '.png', null, null, true /* test mode */)
                );

        $this->arrImages[ $image->getId() ] = $image;
        return $image;
    }


    private function junctionExists(ImageEditor $image) : bool
    {
        return
            (bool)static::getEntityManager()->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM article_image WHERE article_id = ? AND image_id = ?',
                [$this->article->getId(), $image->getId()]
            );
    }


    private function runImagesToArticles(array $arrOptions) : string
    {
        $output = new BufferedOutput();
        $result = static::getService(ImagesToArticlesCommand::class)->run(new ArrayInput($arrOptions), $output);

        $text = $output->fetch();

        $this->assertSame(ImagesToArticlesCommand::SUCCESS, $result, $text);
        return $text;
    }


    /** the row of the fixture article and $image, in the table between the report's $title and its count line */
    private function assertListed(string $output, string $title, string $countLine, ImageEditor $image) : void
    {
        $this->assertMatchesRegularExpression('/^📊 ' . preg_quote($title, '/') . '$/m', $output, "Missing title: $title");
        $this->assertMatchesRegularExpression('/^##\d+## ' . preg_quote($countLine, '/') . '$/m', $output, "Missing count: $countLine");

        $report = strstr( substr( $output, strpos($output, $title) ), $countLine, true );

        $row =
            '/^\|\s*' . preg_quote($this->article->getShortUrl(), '/') . '\s*\|\s*' .
            preg_quote($image->getShortUrl(ImageSize::MAX), '/') . '\s*\|$/m';

        $this->assertMatchesRegularExpression($row, $report, "$title: the fixture's junction must be listed");
    }

    //</editor-fold>
}
