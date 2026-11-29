<?php
namespace App\Tests\ZZ_Commands;

use App\Command\FilesNotFoundCommand;
use App\Service\Cms\File;
use App\Tests\BaseT;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * FilesNotFound writes the two lists of /scarica/da-controllare that compare the Downloads with the files on disk, and
 * nothing else: var/files-missing-on-filesystem.json and var/files-missing-on-database.json. The page prints their text
 * as it is
 */
class FilesNotFoundReportTest extends BaseT
{
    private const string FIXTURE_FILE_PREFIX = 'tli-test-files-not-found-';

    private ?string $strayFilePath = null;


    /**
     * "File mancanti su database" lists the files on disk that no Download points to, each with its last change. It was
     * written in UTC, 1-2 hours behind Italian time, since DateTimeImmutable::createFromTimestamp() gives a +00:00 date
     * (2026-11-29)
     */
    public function testAFileNoDownloadPointsToIsListedWithItsLastChangeInItalianTime() : void
    {
        $projectDir = static::getService(ProjectDir::class);

        $this->strayFilePath =
            $projectDir->getVarDir(File::UPLOADED_FILES_FOLDER_NAME) . uniqid(self::FIXTURE_FILE_PREFIX) . '.txt';

        file_put_contents($this->strayFilePath, 'No Download points to this file');
        touch($this->strayFilePath, new DateTimeImmutable('2026-01-15 10:30:00', new DateTimeZone('UTC'))->getTimestamp());

        $output = new BufferedOutput();
        $result = static::getService(FilesNotFoundCommand::class)->run(new ArrayInput([]), $output);
        $this->assertSame(FilesNotFoundCommand::SUCCESS, $result, $output->fetch());

        $listPath = $projectDir->getVarDirFromFilePath(File::MISSING_ON_DATABASE_FILE_NAME);
        $list = json_decode((string)file_get_contents($listPath), true);
        $this->assertIsArray($list, "FilesNotFound must write the list as JSON");

        $item = array_find($list, fn(array $item) => $item['filepath'] === $this->strayFilePath);
        $this->assertNotNull($item, "A file on disk that no Download points to must be listed");

        $this->assertSame('2026-01-15 11:30:00', $item['lastModified'],
            "The last change must be in Italian time (10:30 UTC is 11:30 in January), as the page prints it");
    }


    /**
     * scripts/uploaded-assets-maintenance.sh hands its arguments to all its commands, and FilesNotFound had no --dry-run:
     * a dry run of the script stopped it with 'The "--dry-run" option does not exist.' (2026-11-29). The Download
     * without its file lives in a transaction rolled back after the test
     */
    public function testADryRunListsAndWritesNothing() : void
    {
        $projectDir = static::getService(ProjectDir::class);
        static::getEntityManager()->getConnection()->beginTransaction();

        // one item for each list: a file on disk no Download points to, a Download whose file isn't on disk
        $this->strayFilePath =
            $projectDir->getVarDir(File::UPLOADED_FILES_FOLDER_NAME) . uniqid(self::FIXTURE_FILE_PREFIX) . '.txt';

        file_put_contents($this->strayFilePath, 'No Download points to this file');

        $download =
            static::getFactory()->createFileEditor()
                ->setTitle( uniqid(self::FIXTURE_FILE_PREFIX) )
                ->setFormat('zip')
                ->setHash( md5( uniqid() ) )
                ->save();

        $arrListPaths = [
            $projectDir->getVarDirFromFilePath(File::MISSING_ON_FILESYSTEM_FILE_NAME),
            $projectDir->getVarDirFromFilePath(File::MISSING_ON_DATABASE_FILE_NAME),
        ];

        $arrListsBefore = array_map($this->readFile(...), $arrListPaths);

        $output = new BufferedOutput();
        $result = static::getService(FilesNotFoundCommand::class)->run(new ArrayInput(['--dry-run' => true]), $output);
        $text   = $output->fetch();
        $this->assertSame(FilesNotFoundCommand::SUCCESS, $result, $text);

        $this->assertSame($arrListsBefore, array_map($this->readFile(...), $arrListPaths), "A dry run must write neither list");
        $this->assertStringContainsString($this->strayFilePath, $text, "A dry run must show the files no Download points to");
        $this->assertStringContainsString($download->getTitle(), $text, "A dry run must show the Downloads whose file is missing");
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        if( !empty($this->strayFilePath) && file_exists($this->strayFilePath) ) {
            unlink($this->strayFilePath);
        }

        $this->strayFilePath = null;
        parent::tearDown();
    }


    private function readFile(string $filePath) : ?string
    {
        return is_file($filePath) ? (string)file_get_contents($filePath) : null;
    }
}
