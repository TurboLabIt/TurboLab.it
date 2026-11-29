<?php
namespace App\Command;

use App\Enum\ImageSize;
use App\Repository\Cms\ImageRepository;
use App\Service\Cms\ImageEditor;
use App\ServiceCollection\Cms\ImageEditorCollection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;


/**
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md
 */
#[AsCommand(name: 'ImagesDelete', description: 'Date the new orphan images, delete the orphans past their deletion date')]
class ImagesDeleteCommand extends AbstractBaseCommand
{
    #[\Override]
    protected bool $allowDryRunOpt      = true;
    protected array $arrDeletedImages   = [];

    public function __construct(protected ImageEditorCollection $images, protected ImageRepository $imageRepository)
    {
        parent::__construct();
    }


    public function __invoke(OutputInterface $output) : int
    {
        // a dry run dates and deletes nothing: its output says what a real run would do
        $isDryRun = $this->isDryRun();

        $this->fxTitle("📅 Dating the new orphans, undating the images back in an article...");
        if($isDryRun) {

            $this->fxInfo("Skipped: a dry run dates nothing");

        } else {

            $arrUpdated = $this->imageRepository->updateOrphanedAt();
            $this->fxOK("##{$arrUpdated['orphaned']}## new orphan(s), ##{$arrUpdated['adopted']}## back in an article");
        }

        $this->fxTitle("🚚 Loading the orphans past their deletion date...");
        $this->images->loadToDelete();
        $count = $this->images->count();
        $this->fxOK("##$count## image(s) loaded");

        if($count === 0) { return $this->endWithSuccess(); }

        $this->fxTitle($isDryRun ? "🔎 Listing them (dry run: none is deleted)..." : "🚮 Deleting...");
        $this->processItems($this->images, $this->deleteOneImage(...));

        $this->fxTitle($isDryRun ? "📊 Image(s) a real run would delete..." : "📊 Deleted image(s)...");
        if( !empty($this->arrDeletedImages) ) {

            $arrDeletedImagesForReport =
                array_map(
                    fn($item) => array_intersect_key($item, array_flip(['imageId', 'imageUrl'])), $this->arrDeletedImages
                );

            new Table($output)
                ->setHeaders(['Image ID', 'Image URL'])
                ->setRows($arrDeletedImagesForReport)
                ->render();
        }

        $deletedImagesNum = count($this->arrDeletedImages);
        $this->fxOK("##$deletedImagesNum## image(s) " . ($isDryRun ? "would be deleted" : "deleted"));

        $this->io->newLine();

        return $this->endWithSuccess();
    }


    protected function deleteOneImage(int $key, ImageEditor $image) : static
    {
        $imageId = $image->getId();
        $this->arrDeletedImages[$imageId] = [
            'imageId'   => $imageId,
            'imageUrl'  => $image->getShortUrl(ImageSize::MAX)
        ];

        // silent: __invoke() already said it's a dry run, not once per image
        if( $this->isNotDryRun(true) ) {
            $image->delete();
        }

        return $this;
    }
}
