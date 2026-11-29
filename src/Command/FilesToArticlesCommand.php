<?php
namespace App\Command;

use App\Entity\Cms\ArticleFile;
use App\Repository\Cms\ArticleFileRepository;
use App\Service\Cms\Article;
use App\Service\Cms\File;
use App\Service\Factory;
use App\Service\HtmlProcessorForDisplay;
use App\Service\User;
use App\ServiceCollection\Cms\ArticleCollection;
use App\ServiceCollection\Cms\FileCollection;
use App\Trait\CommandTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/downloadable-files.md
 */
#[AsCommand(
    name: 'FilesToArticles',
    description: 'Attach each Download to the articles linking it, list unlinked attachments'
)]
class FilesToArticlesCommand extends AbstractBaseCommand
{
    #[\Override]
    protected bool $allowDryRunOpt          = true;
    protected array $arrArticleMap          = [];
    protected array $arrUnlinkedJunctions   = [];
    protected array $arrNewJunctions        = [];
    protected array $arrFilesNotFound       = [];
    protected ?User $systemUser             = null;

    use CommandTrait;


    public function __construct(
        protected ArticleCollection $articles, protected FileCollection $files,
        protected ArticleFileRepository $articleFileRepository, protected EntityManagerInterface $entityManager,
        protected ProjectDir $projectDir, protected UrlGeneratorInterface $urlGenerator, protected Factory $factory
    )
    {
        parent::__construct();
    }


    public function __invoke(OutputInterface $output) : int
    {
        // a dry run attaches nothing and writes no list: its output says what a real run would do
        $isDryRun = $this->isDryRun();

        $this->loadAllArticles($this->articles);

        $this->fxTitle("🔬 Scanning each article text to determine which files it actually uses....");
        $this->processItems($this->articles, $this->scanOneArticle(...));


        $junctions =
            $this
                ->fxTitle("🚚 Loading file-article junctions...")
                ->articleFileRepository->getAllComplete();

        $junctionsNum = count($junctions);
        $this->fxOK("##$junctionsNum## junction(s) loaded");

        $this->loadAllFiles($this->files);

        $this->fxTitle("🔎 Listing the attached files their article doesn't link....");
        $this->processItems($junctions, $this->listOneJunctionIfUnlinked(...));

        $this->fxTitle("📄 Storing the list of attached but unlinked files....");
        if($isDryRun) {

            $this->fxInfo("Skipped: a dry run writes no list");

        } else {

            $filePath = $this->projectDir->getVarDirFromFilePath(File::ATTACHED_BUT_UNUSED_FILE_NAME);
            $this
                ->storeUnlinkedJunctionsToFile($filePath)
                ->fxOK("OK! ##$filePath##");
        }


        $this->fxTitle("🆕 Creating new junctions" . ($isDryRun ? " (dry run: none is created)" : "") . "....");
        $this->processItems($this->arrArticleMap, $this->createNewJunction(...));


        $this->fxTitle("💾 Persisting....");
        if($isDryRun) {

            $this->fxInfo("Skipped: a dry run attaches nothing");

        } else {

            $this->entityManager->flush();
        }


        $this->fxTitle("📊 Attached file(s) their article doesn't link...");
        if( !empty($this->arrUnlinkedJunctions) ) {

            usort($this->arrUnlinkedJunctions, fn(array $arr1, array $arr2) => $arr1["articleId"] <=> $arr2["articleId"]);

            $arrUnlinkedJunctionsForReport =
                array_map(
                    fn($item) => array_intersect_key($item, array_flip(['articleUrl', 'fileUrl', 'authors'])), $this->arrUnlinkedJunctions
                );

            new Table($output)
                ->setHeaders(['Art. URL', 'File URL', 'Author(s)'])
                ->setRows($arrUnlinkedJunctionsForReport)
                ->render();
        }

        $unlinkedJunctionsNum = count($this->arrUnlinkedJunctions);
        $this->fxOK("##$unlinkedJunctionsNum## attached file(s) not linked in their article: listed, not detached (#101)");


        $this->fxTitle($isDryRun ? "📊 Junction(s) a real run would create..." : "📊 Created junction(s)...");
        if( !empty($this->arrNewJunctions) ) {

            usort($this->arrNewJunctions, fn(array $arr1, array $arr2) => $arr1["articleId"] <=> $arr2["articleId"]);

            $arrCreatedJunctionsForReport =
                array_map(
                    fn($item) => array_intersect_key($item, array_flip(['articleUrl', 'fileUrl'])), $this->arrNewJunctions
                );

            new Table($output)
                ->setHeaders(['Art. URL', 'File URL'])
                ->setRows($arrCreatedJunctionsForReport)
                ->render();
        }

        $createdJunctionsNum = count($this->arrNewJunctions);
        $this->fxOK("##$createdJunctionsNum## junction(s) " . ($isDryRun ? "would be created" : "created"));


        $this->fxTitle("⚠️ File(s) not found...");
        if( !empty($this->arrFilesNotFound) ) {

            usort($this->arrFilesNotFound, fn(array $arr1, array $arr2) => $arr1["fileId"] <=> $arr2["fileId"]);

            $arrFilesNotFoundForReport =
                array_map(
                    fn($item) => array_intersect_key($item, array_flip(['articleUrl', 'fileId'])), $this->arrFilesNotFound
                );

            new Table($output)
                ->setHeaders(['File ID', 'Art. URL'])
                ->setRows($arrFilesNotFoundForReport)
                ->render();
        }

        $filesNotFoundNum = count($this->arrFilesNotFound);
        $this->fxOK("##$filesNotFoundNum## file(s) not found");


        $this
            ->fxTitle("Web URL")
            ->fxOK( $this->urlGenerator->generate('app_file_need-fixing', [], UrlGeneratorInterface::ABSOLUTE_URL) );

        $this->io->newLine();

        return $this->endWithSuccess();
    }


    protected function scanOneArticle(int $key, Article $article) : static
    {
        $articleId  = $article->getId();

        $this->arrArticleMap[$articleId] = [
            'articleId' => $articleId,
            'Files'     => []
        ];

        $text = $article->getEntity()->getBody();

        if( empty($text) ) {
            return $this;
        }

        $arrFileIds = [];


        $arrMatchesFilePlaceholder = [];
        preg_match_all(HtmlProcessorForDisplay::REGEX_FILE_PLACEHOLDER, $text,  $arrMatchesFilePlaceholder);

        $arrMatchesFileUrl = [];
        preg_match_all(HtmlProcessorForDisplay::REGEX_FILE_URL, $text,  $arrMatchesFileUrl);

        foreach([$arrMatchesFilePlaceholder, $arrMatchesFileUrl] as $arrMatches) {

            foreach($arrMatches[0] as $match) {
                $value = (int)$match;
                $arrFileIds[$value] = $value;
            }
        }

        $this->arrArticleMap[$articleId]['Files'] = array_values($arrFileIds);

        return $this;
    }


    protected function listOneJunctionIfUnlinked(int $key, ArticleFile $junction) : static
    {
        $article    = $junction->getArticle();
        $articleId  = $article->getId();
        $fileId     = $junction->getFile()->getId();


        if( in_array($articleId, [Article::ID_ABOUT_US, Article::ID_QUALITY_TEST]) ) {

            // special cases! some files are attached to these articles on purpose, but not linked: the logo, the
            // presentation, ... on the "about us" article; the test fixtures' Downloads on the quality-test article
            return $this->removeFromArticleMap($articleId, $fileId);
        }


        /**
         * No grace period, unlike the images (ImagesToArticlesCommand): there it keeps a recent association from being
         * deleted, here nothing is deleted (#101), and the list exists so that the authors link the file. Hiding a
         * Download for 9 months after the article or the link last changed hid every new case, and any save of an
         * article hid the Downloads it still didn't link (2026-11-18)
         */
        $articleFiles = $this->arrArticleMap[$articleId]['Files'] ?? [];
        $isAlreadyAttached = in_array($fileId, $articleFiles);

        if( $isAlreadyAttached ) {
            return $this->removeFromArticleMap($articleId, $fileId);
        }

        $articleService = $this->articles->get($articleId);

        // it's attached, but not linked
        $junctionId = $junction->getId();
        $this->arrUnlinkedJunctions[$junctionId] = [
            'articleId'     => $articleId,
            'fileId'        => $fileId,
            'articleUrl'    => $articleService->getShortUrl(),
            'fileUrl'       => $this->files->get($fileId)->getUrl(),
            'authors'       => ''
        ];

        foreach($articleService->getAuthors() as $author) {

            if( !$author instanceof User ) {
                continue;
            }

            $this->arrUnlinkedJunctions[$junctionId]['authors'] .=
                !empty($this->arrUnlinkedJunctions[$junctionId]['authors']) ? ', ' : '';

            $this->arrUnlinkedJunctions[$junctionId]['authors'] .= $author->getUsername();
        }

        // the junction is listed, never deleted: disabled since https://github.com/TurboLabIt/TurboLab.it/issues/101
        // (if it comes back: a grace period like the images' one, on the delete only, never on the list above)
        //$this->articleFileRepository->delete($junction, false);

        // fail-safe - this shouldn't happen (the file is not linked)
        return $this->removeFromArticleMap($articleId, $fileId);
    }


    protected function removeFromArticleMap(int $articleId, int $fileId) : static
    {
        $articleFiles = $this->arrArticleMap[$articleId]['Files'] ?? [];
        $key = array_search($fileId, $articleFiles);

        if( $key !== false ) {
            unset($this->arrArticleMap[$articleId]['Files'][$key]);
        }

        return $this;
    }


    protected function storeUnlinkedJunctionsToFile(string $filePath) : static
    {
        $arrDataSource = [];
        foreach($this->arrUnlinkedJunctions as $item) {

            $articleId  = $item['articleId'];

            if( !array_key_exists($articleId, $arrDataSource) ) {

                $arrDataSource[$articleId]['Article']   = $this->articles->get($articleId);
                $arrDataSource[$articleId]['Files']     = [];
            }

            $fileId = $item['fileId'];
            $arrDataSource[$articleId]['Files'][$fileId] = $this->files->get($fileId);
        }


        usort($arrDataSource, fn(array $arr1, array $arr2) => $arr2["Article"]->getUpdatedAt() <=>  $arr1["Article"]->getUpdatedAt());


        $arrDataToWrite = [];
        foreach($arrDataSource as $arrItem) {

            $article    = $arrItem['Article'];
            $articleId  = $article->getId();
            $arrDataToWrite[$articleId] = [
                'title'     => $article->getTitle(),
                'url'       => $article->getUrl(),
                'Authors'   => [],
                'Files'     => []
            ];

            $authors = $article->getAuthors();
            foreach($authors as $author) {

                $authorId = $author->getId();
                $arrDataToWrite[$articleId]['Authors'][$authorId] = [
                    'username'  => $author->getUsername(),
                    'url'       => $author->getUrl(),
                ];
            }

            foreach($arrItem['Files'] as $file) {

                $fileId = $file->getId();
                $arrDataToWrite[$articleId]['Files'][$fileId] = [
                    'title' => $file->getTitle(),
                    'url'   => $file->getUrl()
                ];
            }
        }


        file_put_contents($filePath, json_encode($arrDataToWrite, JSON_PRETTY_PRINT) );

        return $this;
    }


    protected function createNewJunction(int $key, array $arrMapItem) : static
    {
        if( empty($arrMapItem["Files"]) ) {
            return $this;
        }

        $articleId  = $arrMapItem['articleId'];
        $article    = $this->articles->get($articleId);

        foreach($arrMapItem["Files"] as $fileId) {

            $file = $this->files->get($fileId);

            $logEntry = [
                'articleId'     => $articleId,
                'fileId'        => $fileId,
                'articleUrl'    => $article->getShortUrl(),
                'fileUrl'       => $file?->getUrl()
            ];

            if( empty($file) ) {

                $this->arrFilesNotFound[] = $logEntry;
                continue;
            }

            $this->arrNewJunctions[] = $logEntry;

            // the junction's user is who attached the file (in the editor: whoever adds it, or saves the text linking it).
            // Nobody did, here: the text links it and this command attaches it. Not the Download's first author, who may
            // have nothing to do with this article, or not exist at all (some old external Downloads have none)
            $systemUser = $this->systemUser ??= $this->factory->createUser()->load(User::ID_SYSTEM);

            $newJunction =
                new ArticleFile()
                    ->setArticle($article->getEntity())
                    ->setFile($file->getEntity())
                    ->setUser( $systemUser->getEntity() )
                    ->setRanking(0);

            // silent: __invoke() already said it's a dry run, not once per junction
            if( $this->isNotDryRun(true) ) {
                $this->articleFileRepository->save($newJunction, false);
            }
        }

        return $this;
    }
}
