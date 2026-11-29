<?php
namespace App\Tests\ZZ_Commands;

use App\Command\SitemapGeneratorCommand;
use App\Tests\BaseT;
use DOMDocument;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * SitemapGenerator builds the sitemap in var/sitemaps_new/, then puts it in place of var/sitemaps/, the folder nginx
 * serves as /sitemap/. A dry run builds it in a new folder of its own, in the system's temporary folder, prints where
 * and leaves it there to be inspected: until 2026-11-29 it emptied and rewrote var/sitemaps_new/, skipping only the
 * swap, and left it there.
 *
 * SitemapGenerator runs in this class only: in another one it could meet this run in another ParaTest worker, and a
 * command finding its own lock taken fails with "already running in another process"
 */
class SitemapGeneratorTest extends BaseT
{
    private ?string $dryRunDir = null;


    public function testSitemapGeneratorCommand() : void
    {
        $this->runSitemapGenerator();

        [$publishedDir, $tempDir] = $this->getRealRunDirs();
        $this->assertFileExists($publishedDir . 'sitemap.xml.gz', "The run must publish the sitemap index");
        $this->assertDirectoryDoesNotExist($tempDir, "The run must move its folder into place");
    }


    public function testADryRunBuildsInAFolderOfItsOwnAndLeavesTheRealRunFoldersAlone() : void
    {
        $arrRealRunDirs = $this->getRealRunDirs();
        $arrBefore      = array_map($this->describeDir(...), $arrRealRunDirs);

        $output = $this->runSitemapGenerator(['--dry-run' => true]);

        $this->assertSame(
            $arrBefore, array_map($this->describeDir(...), $arrRealRunDirs),
            "A dry run must not touch var/sitemaps/ or var/sitemaps_new/"
        );

        $this->assertSame(1, preg_match('/Built in ##([^#]+)##/', $output, $arrMatches), "A dry run must print where it built");
        $this->dryRunDir = $arrMatches[1];

        $this->assertStringStartsWith(
            $this->getSystemTempDir(), $this->dryRunDir, "A dry run must build in the system's temporary folder"
        );

        // the whole sitemap: the index, and every file it lists
        $index = gzdecode( (string)file_get_contents($this->dryRunDir . 'sitemap.xml.gz') );
        $this->assertIsString($index, "The index the dry run built isn't gzip");

        $doc = new DOMDocument();
        $this->assertTrue($doc->loadXML($index), "The index the dry run built is not well-formed XML");

        $arrListedFiles = [];
        foreach($doc->getElementsByTagName('loc') as $loc) {
            $arrListedFiles[] = basename($loc->textContent);
        }

        $this->assertContains('site_0.xml.gz', $arrListedFiles);
        $this->assertContains('forum_0.xml.gz', $arrListedFiles);

        foreach($arrListedFiles as $fileName) {
            $this->assertFileExists($this->dryRunDir . $fileName, "The index lists a file the dry run didn't build");
        }
    }


    #[\Override]
    protected function tearDown() : void
    {
        // the dry run leaves its folder to be inspected: the test's goes
        if(
            !empty($this->dryRunDir) &&
            str_starts_with($this->dryRunDir, $this->getSystemTempDir()) && str_contains($this->dryRunDir, '-dry-run-')
        ) {
            new Filesystem()->remove($this->dryRunDir);
        }

        $this->dryRunDir = null;
        parent::tearDown();
    }


    private function getSystemTempDir() : string { return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR; }


    /** [published, temporary] */
    private function getRealRunDirs() : array
    {
        $projectDir = static::getService(ProjectDir::class);

        return [
            $projectDir->getVarDir(SitemapGeneratorCommand::VAR_PATH),
            $projectDir->getVarDir(SitemapGeneratorCommand::VAR_PATH_TEMP)
        ];
    }


    /** null for a folder that isn't there: a dry run must not create it either */
    private function describeDir(string $path) : ?array
    {
        clearstatcache();

        if( !is_dir($path) ) {
            return null;
        }

        $arrFiles = [];
        foreach( array_diff(scandir($path) ?: [], ['.', '..']) as $fileName ) {

            $filePath = $path . $fileName;
            $arrFiles[$fileName] = [filesize($filePath), filemtime($filePath), md5_file($filePath)];
        }

        return ['inode' => fileinode($path), 'files' => $arrFiles];
    }


    private function runSitemapGenerator(array $arrOptions = []) : string
    {
        $output = new BufferedOutput();
        $result = static::getService(SitemapGeneratorCommand::class)->run(new ArrayInput($arrOptions), $output);
        $text   = $output->fetch();

        $this->assertSame(SitemapGeneratorCommand::SUCCESS, $result, $text);
        return $text;
    }
}
