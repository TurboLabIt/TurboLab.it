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
 * "File mancanti su database" (/scarica/da-controllare) lists the files on disk that no Download points to, each with
 * its last change: the page prints the text FilesNotFound writes in var/files-missing-on-database.json as it is. It was
 * written in UTC, 1-2 hours behind Italian time, since DateTimeImmutable::createFromTimestamp() gives a +00:00 date
 * (2026-11-29)
 */
class FilesNotFoundReportTest extends BaseT
{
    private const string FIXTURE_FILE_PREFIX = 'tli-test-files-not-found-';

    private ?string $strayFilePath = null;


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


    #[\Override]
    protected function tearDown() : void
    {
        if( !empty($this->strayFilePath) && file_exists($this->strayFilePath) ) {
            unlink($this->strayFilePath);
        }

        $this->strayFilePath = null;
        parent::tearDown();
    }
}
