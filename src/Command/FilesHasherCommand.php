<?php
namespace App\Command;

use App\Service\Cms\FileEditor;
use App\ServiceCollection\Cms\FileEditorCollection;
use App\Trait\CommandTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;


/**
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/downloadable-files.md
 */
#[AsCommand(name: 'FilesHasher', description: 'Update each Download\'s MD5 hash from its file or URL')]
class FilesHasherCommand extends AbstractBaseCommand
{
    #[\Override]
    protected bool $allowDryRunOpt  = true;
    protected array $arrHashedFiles = [];

    use CommandTrait;


    public function __construct(protected FileEditorCollection $files, protected EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }


    public function __invoke(OutputInterface $output) : int
    {
        // a dry run computes every hash and saves none: its output says what a real run would do
        $isDryRun = $this->isDryRun();

        $this->loadAllFiles($this->files);

        $this->fxTitle("#️⃣ Hashing" . ($isDryRun ? " (dry run: no hash is saved)..." : "..."));
        $this->processItems($this->files, $this->hashOneFile(...), null, $this->buildItemTitle(...));

        $this->fxTitle("💾 Persisting....");
        if($isDryRun) {

            $this->fxInfo("Skipped: a dry run writes nothing");

        } else {

            $this->entityManager->flush();
        }

        $this->fxTitle($isDryRun ? "📊 File(s) a real run would hash..." : "📊 Hashed file(s)...");
        if( !empty($this->arrHashedFiles) ) {

            new Table($output)
                ->setHeaders(['ID', 'Title'])
                ->setRows($this->arrHashedFiles)
                ->render();
        }

        $hashedFilesNum = count($this->arrHashedFiles);
        $this->fxOK("##$hashedFilesNum## file(s) " . ($isDryRun ? "would be hashed" : "hashed"));

        $this->io->newLine();

        return $this->endWithSuccess();
    }


    protected function hashOneFile(int $key, FileEditor $file) : static
    {
        $oldHash    = $file->getHash();
        $url        = $file->getEntity()->getUrl();
        $path       = $file->getOriginalFilePath();

        if( !empty($url) ) {

            $newHash = md5($url);

        } elseif( !is_readable($path) ) {

            return $this->fxWarning("File ##" . $file->getId() . "## (" . $file->getTitle() . ") not found in ##$path##");

        } else {

            $newHash = md5_file($path);
        }

        if( $oldHash == $newHash ) {
            return $this;
        }

        // a dry run doesn't even change the entity: anything flushing the entity manager afterwards would write it.
        // Silent: __invoke() already said it's a dry run, not once per file
        if( $this->isNotDryRun(true) ) {
            $file->setHash($newHash);
        }

        $this->arrHashedFiles[] = [
            'id'    => $file->getId(),
            'title' => $file->getTitle(),
        ];

        return $this;
    }
}
