<?php
namespace App\Tests\ZZ_Commands;

use App\Command\FilesHasherCommand;
use App\Service\Cms\FileEditor;
use App\Tests\BaseT;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;


/**
 * FilesHasher stores each Download's MD5 (`file.hash`): of its file, or of its URL for an external one, and lists the
 * Downloads whose hash it changed. A dry run computes them all and saves none: it used to print "##N## file(s) hashed"
 * for hashes it hadn't saved, and it gave the entities their new hash anyway, for whatever flushed the entity manager
 * next to write.
 *
 * The fixtures live in a transaction rolled back after each test, and so does what a run writes to the database: it
 * hashes every Download, other tests' fixtures included. FilesHasher runs in this class only: a command locks itself
 * while it runs, and the same command in another ParaTest worker would fail
 */
class FilesHasherTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-files-hasher-';


    public function testARealRunSavesTheNewHashAndListsOnlyWhatItChanged() : void
    {
        $this->beginFixtures();
        $stale      = $this->newDownloadWithAStaleHash();
        $upToDate   = $this->newDownload();

        $output = $this->runFilesHasher();

        $this->assertSame( md5( (string)$stale->getExternalDownloadUrl() ), $this->storedHash($stale), "A real run must save the new hash");

        $this->assertListed($output, 'Hashed file(s)...', 'file(s) hashed', $stale);
        $this->assertDoesNotMatchRegularExpression($this->buildRowRegex($upToDate), $output,
            "A Download whose hash is already right must not be listed");
    }


    public function testADryRunListsWhatItWouldHashAndWritesNothing() : void
    {
        $this->beginFixtures();
        $stale      = $this->newDownloadWithAStaleHash();
        $staleHash  = $this->storedHash($stale);

        $output = $this->runFilesHasher(true);

        // nothing left for a later flush to write, either
        static::getEntityManager()->flush();
        $this->assertSame($staleHash, $this->storedHash($stale), "A dry run must save no hash");

        $this->assertListed($output, 'File(s) a real run would hash...', 'file(s) would be hashed', $stale);
        $this->assertStringContainsString('Skipped: a dry run writes nothing', $output);

        $this->assertDoesNotMatchRegularExpression('/Hashed file|file\(s\) hashed$/m', $output,
            "A dry run must not say it hashed anything");
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    private function beginFixtures() : void { static::getEntityManager()->getConnection()->beginTransaction(); }


    /** an external Download (nothing on disk): its hash is the MD5 of its URL */
    private function newDownload() : FileEditor
    {
        return
            static::getFactory()->createFileEditor()
                ->createFromUrl(
                    'https://example.com/' . uniqid(self::FIXTURE_TITLE_PREFIX) . '.zip',
                    uniqid(self::FIXTURE_TITLE_PREFIX), 'zip'
                );
    }


    /**
     * A Download whose stored hash isn't its URL's, saved through its entity: the run gets that same entity from the
     * entity manager, and must find in it what the database has
     */
    private function newDownloadWithAStaleHash() : FileEditor
    {
        $file = $this->newDownload();
        $file->setHash( md5( uniqid(self::FIXTURE_TITLE_PREFIX . 'stale-') ) )->save();

        $this->assertNotSame( md5( (string)$file->getExternalDownloadUrl() ), $this->storedHash($file),
            "Fixture: the stored hash must be stale");

        return $file;
    }


    private function storedHash(FileEditor $file) : string
    {
        return
            (string)static::getEntityManager()->getConnection()->fetchOne(
                'SELECT hash FROM file WHERE id = ?', [$file->getId()]
            );
    }


    private function runFilesHasher(bool $dryRun = false) : string
    {
        $output = new BufferedOutput();
        $result =
            static::getService(FilesHasherCommand::class)
                ->run(new ArrayInput($dryRun ? ['--dry-run' => true] : []), $output);

        $text = $output->fetch();
        $this->assertSame(FilesHasherCommand::SUCCESS, $result, mb_substr($text, -3000));

        return $text;
    }


    private function buildRowRegex(FileEditor $file) : string
    {
        return '/^\|\s*' . $file->getId() . '\s*\|\s*' . preg_quote((string)$file->getTitle(), '/') . '\s*\|$/m';
    }


    /** the row of $file, in the table between the report's $title and its count line */
    private function assertListed(string $output, string $title, string $countLine, FileEditor $file) : void
    {
        $this->assertMatchesRegularExpression('/^📊 ' . preg_quote($title, '/') . '$/m', $output, "Missing title: $title");
        $this->assertMatchesRegularExpression('/^##\d+## ' . preg_quote($countLine, '/') . '$/m', $output, "Missing count: $countLine");

        $report = strstr( substr( $output, strpos($output, $title) ), $countLine, true );
        $this->assertMatchesRegularExpression($this->buildRowRegex($file), $report, "$title: the fixture must be listed");
    }
    //</editor-fold>
}
