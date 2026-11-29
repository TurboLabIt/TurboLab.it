<?php
namespace App\Command;

use App\Entity\Cms\ArticleImage;
use App\Enum\ImageSize;
use App\Repository\Cms\ArticleImageRepository;
use App\Repository\Cms\ImageRepository;
use App\Service\Cms\Article;
use App\Service\Cms\Image;
use App\Service\HtmlProcessorForDisplay;
use App\ServiceCollection\Cms\ArticleCollection;
use App\ServiceCollection\Cms\ImageCollection;
use App\Trait\CommandTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;

use function Symfony\Component\Clock\now;


/**
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md
 */
#[AsCommand(
    name: 'ImagesToArticles',
    description:
        'Attach (via ArticleImage junction) each image to the article(s) using it, remove the unused junctions when ' .
        'neither they nor their article changed in ' . ImageRepository::ORPHANS_AFTER_MONTHS . ' months, list the ' .
        'images the articles show and the database no longer has'
)]
class ImagesToArticlesCommand extends AbstractBaseCommand
{
    #[\Override]
    protected bool $allowDryRunOpt          = true;
    protected array $arrArticleMap          = [];
    protected array $arrDeletedJunctions    = [];
    protected array $arrNewJunctions        = [];
    protected array $arrImagesNotFound      = [];

    use CommandTrait;


    public function __construct(
        protected ArticleCollection $articles, protected ImageCollection $images,
        protected ArticleImageRepository $articleImageRepository, protected HtmlProcessorForDisplay $htmlProcessor,
        protected EntityManagerInterface $entityManager
    )
    {
        parent::__construct();
    }


    public function __invoke(OutputInterface $output) : int
    {
        // a dry run creates and deletes nothing: its report says what a real run would do
        $isDryRun = $this->isDryRun();

        $this->loadAllArticles($this->articles);

        $this->fxTitle("🔬 Scanning each article text to determine which images it actually uses...");
        $this->processItems($this->articles, $this->scanOneArticle(...));


        $junctions =
            $this
                ->fxTitle("🚚 Loading image-article junctions...")
                ->articleImageRepository->getAllComplete();

        $junctionsNum = count($junctions);
        $this->fxOK("##$junctionsNum## junction(s) loaded");


        $this
            ->fxTitle("🚚 Loading images...")
            ->images->loadAll();

        $imagesNum = $this->images->count();
        $this->fxOK("##$imagesNum## image(s) loaded");


        $months = ImageRepository::ORPHANS_AFTER_MONTHS;
        $this->fxTitle(
            "🚮 Deleting the unused junctions, when neither they nor their article changed in $months months" .
            ($isDryRun ? " (dry run: none is deleted)..." : "...")
        );
        $this->processItems($junctions, $this->deleteOneJunctionIfUnused(...));


        $this->fxTitle("🆕 Creating new junctions" . ($isDryRun ? " (dry run: none is created)..." : "..."));
        $this->processItems($this->arrArticleMap, $this->createNewJunction(...));


        $this->fxTitle("💾 Persisting...");
        if($isDryRun) {

            $this->fxInfo("Skipped: a dry run writes nothing");

        } else {

            $this->entityManager->flush();
        }


        $this
            ->reportJunctions(
                $output, $this->arrDeletedJunctions,
                $isDryRun ? "📊 Junction(s) a real run would delete..." : "📊 Deleted junction(s)...",
                $isDryRun ? "would be deleted" : "deleted"
            )
            ->reportJunctions(
                $output, $this->arrNewJunctions,
                $isDryRun ? "📊 Junction(s) a real run would create..." : "📊 Created junction(s)...",
                $isDryRun ? "would be created" : "created"
            )
            ->reportImagesNotFound($output);

        $this->io->newLine();

        return $this->endWithSuccess();
    }


    protected function reportJunctions(OutputInterface $output, array $arrJunctions, string $title, string $done) : static
    {
        $this->fxTitle($title);
        if( !empty($arrJunctions) ) {

            usort($arrJunctions, fn(array $arr1, array $arr2) => $arr1["articleId"] <=> $arr2["articleId"]);

            new Table($output)
                ->setHeaders(['Art. URL', 'Img URL'])
                ->setRows( array_map(fn(array $item) => [$item['articleUrl'], $item['imageUrl']], $arrJunctions) )
                ->render();
        }

        $junctionsNum = count($arrJunctions);
        return $this->fxOK("##$junctionsNum## junction(s) $done");
    }


    /**
     * The images an article's text shows and the database no longer has: readers see the 404 image in their place.
     * Nothing writes or fixes them, here: the list is for whoever edits those articles (mostly old TLI1 texts)
     */
    protected function reportImagesNotFound(OutputInterface $output) : static
    {
        $this->fxTitle("⚠️ Image(s) the articles show and the database no longer has (readers see the 404 image)...");

        $arrByArticle = [];
        foreach($this->arrImagesNotFound as $item) {

            $articleId = $item['articleId'];
            $arrByArticle[$articleId] ??= ['articleId' => $articleId, 'articleUrl' => $item['articleUrl'], 'imageIds' => []];
            $arrByArticle[$articleId]['imageIds'][] = $item['imageId'];
        }

        if( !empty($arrByArticle) ) {

            ksort($arrByArticle);

            new Table($output)
                ->setHeaders(['Art. ID', 'Art. URL', 'Missing image ID(s)'])
                ->setRows(
                    array_map(function(array $item) {

                        sort($item['imageIds']);
                        return [$item['articleId'], $item['articleUrl'], implode(', ', $item['imageIds'])];

                    }, $arrByArticle)
                )
                ->render();
        }

        $imagesNotFoundNum  = count($this->arrImagesNotFound);
        $articlesNum        = count($arrByArticle);
        return $this->fxOK("##$imagesNotFoundNum## missing image(s) in ##$articlesNum## article(s)");
    }


    protected function scanOneArticle(int $key, Article $article) : static
    {
        $articleId  = $article->getId();
        $articleUrl = $article->getShortUrl();

        $this->arrArticleMap[$articleId] = [
            'articleId' => $articleId,
            'Images'    => []
        ];

        $spotlightId = $article->getSpotlight()?->getId();
        if( !empty($spotlightId) ) {
            $this->arrArticleMap[$articleId]['Images'][] = $spotlightId;
        }

        $text = $article->getEntity()->getBody();

        if( empty($text) ) {
            return $this;
        }

        $domDoc = $this->htmlProcessor->parseHTML($text);
        if( $domDoc === false ) {
            $this->endWithError("Parsing of article ## $articleUrl ## failed");
        }

        $imgNodes = $domDoc->getElementsByTagName('img');
        if( $imgNodes->length === 0 ) {
            return $this;
        }

        foreach($imgNodes as $img) {

            $arrMatches = [];
            $src        = $img->getAttribute('src');
            $found      = preg_match(HtmlProcessorForDisplay::REGEX_IMAGE_PLACEHOLDER, $src, $arrMatches);

            if( !$found ) {
                $found = preg_match(HtmlProcessorForDisplay::REGEX_IMAGE_SHORTURL, $src, $arrMatches);
            }

            if( !$found ) {
                $this->endWithError("Extracting image ID from article ## $articleUrl ## failed");
            }

            $this->arrArticleMap[$articleId]['Images'][] = (int)$arrMatches[0];
        }

        $this->arrArticleMap[$articleId]['Images'] = array_unique($this->arrArticleMap[$articleId]['Images']);

        return $this;
    }


    protected function deleteOneJunctionIfUnused(int $key, ArticleImage $junction) : static
    {
        $article    = $junction->getArticle();
        $articleId  = $article->getId();
        $imageId    = $junction->getImage()->getId();


        if( $articleId == Article::ID_ABOUT_US && in_array($imageId, [Image::ID_404, Image::ID_DEFAULT_SPOTLIGHT]) ) {

            // special case! these images are attached on the "about us" article, but not used
            return $this->removeFromArticleMap($articleId, $imageId);
        }


        $dateCutoff = now('-' . ImageRepository::ORPHANS_AFTER_MONTHS . ' months');
        if( $junction->getUpdatedAt() > $dateCutoff ||  $article->getUpdatedAt() > $dateCutoff ) {

            // don't delete "too new" assoc
            return $this->removeFromArticleMap($articleId, $imageId);
        }


        $articleImages = $this->arrArticleMap[$articleId]['Images'] ?? [];
        $isAlreadyAttached = in_array($imageId, $articleImages);

        if( $isAlreadyAttached ) {
            return $this->removeFromArticleMap($articleId, $imageId);
        }


        // it's attached, but not shown
        $junctionId = $junction->getId();
        $this->arrDeletedJunctions[$junctionId] = [
            'articleId'     => $articleId,
            'imageId'       => $imageId,
            'articleUrl'    => $this->articles->get($articleId)->getShortUrl(),
            'imageUrl'      => $this->images->get($imageId)->getShortUrl(ImageSize::MAX)
        ];

        // a dry run doesn't even schedule it: anything flushing the entity manager afterwards would write it
        if( $this->isNotDryRun(true) ) {
            $this->articleImageRepository->delete($junction, false);
        }

        // fail-safe - this shouldn't happen (the image is not shown)
        return $this->removeFromArticleMap($articleId, $imageId);
    }


    protected function removeFromArticleMap(int $articleId, int $imageId) : static
    {
        $articleImages = $this->arrArticleMap[$articleId]['Images'] ?? [];
        $key = array_search($imageId, $articleImages);

        if( $key !== false ) {
            unset($this->arrArticleMap[$articleId]['Images'][$key]);
        }

        return $this;
    }


    protected function createNewJunction(int $key, array $arrMapItem) : static
    {
        if( empty($arrMapItem["Images"]) ) {
            return $this;
        }

        $articleId  = $arrMapItem['articleId'];
        $article    = $this->articles->get($articleId);

        foreach($arrMapItem["Images"] as $imageId) {

            $image = $this->images->get($imageId);

            if( empty($image) && $articleId == Article::ID_QUALITY_TEST ) {
                // special case! it uses a non-existing image, but it must be kept
                continue;
            }

            $logEntry = [
                'articleId'     => $articleId,
                'imageId'       => $imageId,
                'articleUrl'    => $article->getShortUrl(),
                'imageUrl'      => $image?->getShortUrl(ImageSize::MAX)
            ];

            if( empty($image) ) {

                $this->arrImagesNotFound[] = $logEntry;
                continue;
            }

            $this->arrNewJunctions[] = $logEntry;

            // as for the deletions: not even persisted
            if( $this->isDryRun(true) ) {
                continue;
            }

            $newJunction =
                new ArticleImage()
                    ->setArticle($article->getEntity())
                    ->setImage($image->getEntity())
                    ->setRanking(0);

            $this->articleImageRepository->save($newJunction, false);
        }

        return $this;
    }
}
