<?php
namespace App\Command;

use App\Service\Cms\File;
use App\ServiceCollection\Cms\FileCollection;
use App\Trait\CommandTrait;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/downloadable-files.md
 */
#[AsCommand(name: 'FilesNotFound', description: 'List the files missing on disk or in the database')]
class FilesNotFoundCommand extends AbstractBaseCommand
{
    #[\Override]
    protected bool $allowDryRunOpt          = true;
    protected string $filesUploadDir        = '';
    protected array $arrFilesOnFilesystem   = [];
    protected array $arrFilesByPath         = [];
    protected array $arrMissingOnFilesystem = [];
    protected array $arrMissingOnDatabase   = [];

    use CommandTrait;


    public function __construct(
        protected FileCollection $files, protected ProjectDir $projectDir, protected UrlGeneratorInterface $urlGenerator
    )
    {
        parent::__construct();
    }


    public function __invoke(OutputInterface $output) : int
    {
        // the two lists are all this command writes: a dry run shows them and writes neither
        $isDryRun = $this->isDryRun();

        $this->loadAllFiles($this->files);

        $this->fxTitle('🔍 Scanning the file system...');
        $this->filesUploadDir = $this->projectDir->getVarDir(File::UPLOADED_FILES_FOLDER_NAME);
        $this
            ->fxInfo($this->filesUploadDir)
            ->scanFilesFolder();

        $scanFilesNum = count($this->arrFilesOnFilesystem);
        $this->fxOK("##$scanFilesNum## file(s) found on disk");


        $this->fxTitle("🔬 Matching each database entity with its file....");
        $this->processItems($this->files, $this->matchEntitiesToFilesystem(...));

        $arrMissingOnFilesystem = $this->buildMissingOnFilesystemList();

        $this->fxTitle("📊 File(s) missing on disk...");
        if( !empty($arrMissingOnFilesystem) ) {

            $arrRows = [];
            foreach($arrMissingOnFilesystem as $fileId => $item) {
                $arrRows[] = [$fileId, $item['title'], $item['url']];
            }

            new Table($output)
                ->setHeaders(['File ID', 'Title', 'File URL'])
                ->setRows($arrRows)
                ->render();
        }

        $missingOnFilesystemNum = count($arrMissingOnFilesystem);
        $this->fxWarning("##$missingOnFilesystemNum## file(s) missing on disk");

        $this->storeList(File::MISSING_ON_FILESYSTEM_FILE_NAME, $arrMissingOnFilesystem, $isDryRun);


        $this
            ->fxTitle("🗺️ Indexing database entities by file path....")
            ->indexFilesByPath();

        $this->fxTitle("🔬 Matching each file with its database entity....");
        $this->processItems($this->arrFilesOnFilesystem, $this->matchFilesystemToEntities(...));

        $arrMissingOnDatabase = $this->buildMissingOnDatabaseList();

        $this->fxTitle("📊 File(s) missing on database...");
        if( !empty($arrMissingOnDatabase) ) {

            new Table($output)
                ->setHeaders(['File path', 'Last modified'])
                ->setRows( array_map(fn(array $item) => [$item['filepath'], $item['lastModified']], $arrMissingOnDatabase) )
                ->render();
        }

        $missingOnDatabaseNum = count($arrMissingOnDatabase);
        $this->fxWarning("##$missingOnDatabaseNum## file(s) missing on database");

        $this->storeList(File::MISSING_ON_DATABASE_FILE_NAME, $arrMissingOnDatabase, $isDryRun);


        $this
            ->fxTitle("Web URL")
            ->fxOK( $this->urlGenerator->generate('app_file_need-fixing', [], UrlGeneratorInterface::ABSOLUTE_URL) );

        return $this->endWithSuccess();
    }


    protected function scanFilesFolder() : static
    {
        $this->arrFilesOnFilesystem =
            array_filter(
                array_map( fn($item) => $this->filesUploadDir . $item,  scandir($this->filesUploadDir) ),
                is_file(...)
            );

        //reindex
        $this->arrFilesOnFilesystem = array_values($this->arrFilesOnFilesystem);

        return $this;
    }


    protected function matchEntitiesToFilesystem(int $key, File $file) : static
    {
        if( !$file->isLocal() ) {
            return $this;
        }

        $filePath = $file->getOriginalFilePath();

        if( !in_array($filePath, $this->arrFilesOnFilesystem) ) {

            $fileId = $file->getId();
            $this->arrMissingOnFilesystem[$fileId] = $file;
        }

        return $this;
    }


    protected function buildMissingOnFilesystemList() : array
    {
        usort($this->arrMissingOnFilesystem, fn(File $file1, File $file2) => $file2->getUpdatedAt() <=>  $file1->getUpdatedAt());

        $arrDataSource = [];
        foreach($this->arrMissingOnFilesystem as $file) {

            $fileId = (string)$file->getId();
            $arrDataSource[$fileId] = [
                'title'     => $file->getTitle(),
                'url'       => $file->getUrl(),
                'Authors'   => [],
                'Articles'  => [],
            ];

            $arrAuthors = $file->getAuthors();
            foreach($arrAuthors as $author) {

                $authorId = $author->getId();
                $arrDataSource[$fileId]['Authors'][$authorId] = [
                    'username'  => $author->getUsername(),
                    'url'       => $author->getUrl(),
                ];
            }

            $arrArticles = $file->getArticles();
            foreach($arrArticles as $article) {

                $articleId = $article->getId();
                $arrDataSource[$fileId]['Articles'][$articleId] = [
                    'title' => $article->getTitle(),
                    'url'   => $article->getUrl()
                ];

                $arrAuthors = $article->getAuthors();
                foreach($arrAuthors as $author) {

                    $authorId = $author->getId();
                    $arrDataSource[$fileId]['Authors'][$authorId] = [
                        'username'  => $author->getUsername(),
                        'url'       => $author->getUrl(),
                    ];
                }
            }
        }

        return $arrDataSource;
    }


    protected function indexFilesByPath() : static
    {
        foreach($this->files as $file) {

            // an external Download has no file on disk (its path is null)
            if( !$file->isLocal() ) {
                continue;
            }

            $filePath = $file->getOriginalFilePath();
            $this->arrFilesByPath[$filePath] = null;
        }

        return $this;
    }


    protected function matchFilesystemToEntities(int $key, string $filepath) : static
    {
        if( !array_key_exists($filepath, $this->arrFilesByPath) ) {
            $this->arrMissingOnDatabase[] = $filepath;
        }

        return $this;
    }


    protected function buildMissingOnDatabaseList() : array
    {
        usort($this->arrMissingOnDatabase, fn(string $filepath1, string $filepath2) => filemtime($filepath2) <=>  filemtime($filepath1));

        // createFromTimestamp() gives a UTC date, and the page prints this text as it is: in Italian time, not 1-2 hours behind
        $defaultTimeZone = new DateTimeZone( date_default_timezone_get() );

        $arrDataSource = [];
        foreach($this->arrMissingOnDatabase as $filepath) {

            $arrDataSource[] = [
                'filepath'      => $filepath,
                'filename'      => basename($filepath),
                'lastModified'  =>
                    DateTimeImmutable::createFromTimestamp( filemtime($filepath) )
                        ->setTimezone($defaultTimeZone)->format('Y-m-d H:i:s'),
            ];
        }

        return $arrDataSource;
    }


    protected function storeList(string $fileName, array $arrList, bool $isDryRun) : static
    {
        $this->fxTitle("📄 Storing the list to json....");

        if($isDryRun) {
            return $this->fxInfo("Skipped: a dry run writes no list");
        }

        $filePath = $this->projectDir->getVarDirFromFilePath($fileName);
        file_put_contents($filePath, json_encode($arrList, JSON_PRETTY_PRINT) );

        return $this->fxOK("OK! ##$filePath##");
    }
}
