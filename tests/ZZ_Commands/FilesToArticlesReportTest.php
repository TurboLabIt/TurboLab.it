<?php
namespace App\Tests\ZZ_Commands;

use App\Command\FilesToArticlesCommand;
use App\Enum\ArticleFormat;
use App\Service\Cms\Article;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\File;
use App\Service\Cms\FileEditor;
use App\Service\HtmlProcessorForDisplay;
use App\Service\User;
use App\Tests\BaseT;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * FilesToArticles attaches each Download an article's text links and the article doesn't have, and lists for "File da
 * controllare" (/scarica/da-controllare) every Download attached to an article and not linked in its text, however
 * recent: the list is var/files-orphans.json. It used to leave a Download out until both the article and the link were
 * 9 months old, so every new case stayed hidden, and any save of an article hid the Downloads it still didn't link
 * (2026-11-18). The 9 months still hold for the images, where they keep an article that is being written from losing
 * its gallery (ImagesToArticlesCommand).
 *
 * The fixtures live in a transaction rolled back after each test, and so does what a run writes to the database: it
 * attaches every Download linked and not attached, other tests' fixtures included, which no other process may see
 */
class FilesToArticlesReportTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-files-to-articles-';

    private string|false $columns = false;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        // with no terminal, Symfony asks `stty` for the width at every redraw of a progress bar, and the command's bars
        // redraw at every item: ~10,000 processes, 18 of the 22 seconds a run took (2026-11-29)
        $this->columns = getenv('COLUMNS');
        putenv('COLUMNS=80');
    }


    public function testADownloadAttachedAndNotLinkedIsListedAndKept() : void
    {
        $this->beginFixtures();
        $article    = $this->newArticle();
        $file       = $this->newDownload();
        $article->addFile( $file, static::getUser(User::ID_SYSTEM) );
        static::getEntityManager()->flush();

        $output = $this->runFilesToArticles();

        $list = $this->readList();
        $this->assertArrayHasKey($article->getId(), $list,
            "An article with a Download attached and not linked must be listed, even when it changed just now");
        $this->assertArrayHasKey($file->getId(), $list[$article->getId()]['Files'],
            "A Download attached and not linked must be listed, even when it was attached just now");

        $this->assertSame(1, $this->countJunctions($article, $file),
            "A Download attached and not linked stays attached: the junctions are listed, never deleted (#101)");
        $this->assertStringContainsString($file->getUrl(), $output,
            "The output must list the Downloads attached and not linked");

        $commandLines = $this->commandLines($output);
        $this->assertDoesNotMatchRegularExpression('/delet/i', $commandLines, "Nothing is deleted: the output must not say it is");
        $this->assertStringContainsString('listed, not detached', $commandLines,
            "The output must say that the Downloads attached and not linked are listed and stay attached");
    }


    /**
     * The quality-test article carries Downloads for the tests, some of them on purpose not linked in its text (the
     * logo, a registry file): it's never in the list, like the "about us" article
     */
    public function testTheQualityTestArticleIsNeverListed() : void
    {
        $this->beginFixtures();
        $article = static::getFactory()->createArticle()->load(Article::ID_QUALITY_TEST);

        $attachedIds = array_map( fn($file) => (int)$file->getId(), array_values( $article->getFiles() ) );
        preg_match_all(HtmlProcessorForDisplay::REGEX_FILE_PLACEHOLDER, (string)$article->getEntity()->getBody(), $arrMatches);

        if( empty( array_diff($attachedIds, array_map(intval(...), $arrMatches[0])) ) ) {
            $this->markTestSkipped("The quality-test article links every Download it has: nothing that could be listed");
        }

        $this->runFilesToArticles();

        $this->assertArrayNotHasKey(Article::ID_QUALITY_TEST, $this->readList(),
            "The quality-test article's Downloads are attached on purpose: it must never be in the list");
    }


    /**
     * A junction's user is who attached the Download, and here nobody did: the text links it and the command attaches
     * it. It took the Download's first author, and stopped with an Error on a Download with none (7 external ones on
     * dev0, 2026-11-29)
     */
    public function testADownloadLinkedAndNotAttachedIsAttachedAsTheSystemUser() : void
    {
        $this->beginFixtures();

        $withoutAuthors = $this->newDownload();
        $this->assertEmpty($withoutAuthors->getAuthors(), "Fixture: the Download must have no author");

        $withAuthor = $this->newDownload();
        $withAuthor->addAuthor( static::getUser() );
        $withAuthor->save();

        $article = $this->newArticle(
            '<p>Scarica <a href="==###file::id::' . $withoutAuthors->getId() . '###==">il primo</a> e ' .
            '<a href="==###file::id::' . $withAuthor->getId() . '###==">il secondo</a>.</p>'
        );

        $this->runFilesToArticles();

        foreach([$withoutAuthors, $withAuthor] as $file) {

            $this->assertSame(1, $this->countJunctions($article, $file), "A Download the text links must be attached");
            $this->assertSame(User::ID_SYSTEM, $this->junctionUserId($article, $file),
                "Nobody attached the Download by hand: the junction must be the System user's, not one of its authors'");
        }
    }


    public function testADryRunListsAndWritesNothing() : void
    {
        $this->beginFixtures();

        $listed     = $this->newArticle();
        $unlinked   = $this->newDownload();
        $listed->addFile( $unlinked, static::getUser(User::ID_SYSTEM) );
        static::getEntityManager()->flush();

        $linked = $this->newDownload();
        $linked->addAuthor( static::getUser() );
        $linked->save();
        $linker = $this->newArticle('<p>Scarica <a href="==###file::id::' . $linked->getId() . '###==">il file</a>.</p>');

        $listBefore = $this->readListFile();

        $output = $this->runFilesToArticles(true);

        $this->assertSame($listBefore, $this->readListFile(), "A dry run must not write the list");
        $this->assertSame(0, $this->countJunctions($linker, $linked), "A dry run must attach nothing");
        $this->assertStringContainsString($unlinked->getUrl(), $output, "A dry run must show what the list would get");
        $this->assertStringContainsString($linked->getUrl(), $output, "A dry run must show what a real run would attach");
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        putenv( $this->columns === false ? 'COLUMNS' : "COLUMNS={$this->columns}" );

        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    private function beginFixtures() : void { static::getEntityManager()->getConnection()->beginTransaction(); }


    /** a draft whose text goes straight into the entity: ArticleEditor::setBody() would attach every Download it links */
    private function newArticle(string $body = '<p>Nessun Download linkato.</p>') : ArticleEditor
    {
        $article =
            static::getFactory()->createArticleEditor()
                ->setTitle( uniqid(self::FIXTURE_TITLE_PREFIX) )
                ->setFormat(ArticleFormat::ARTICLE)
                ->addAuthor( static::getUser() );

        $article->getEntity()->setBody($body);

        return $article->save();
    }


    /** an external Download (nothing on disk) with no author, as the old external ones */
    private function newDownload() : FileEditor
    {
        return
            static::getFactory()->createFileEditor()
                ->createFromUrl(
                    'https://example.com/' . uniqid(self::FIXTURE_TITLE_PREFIX) . '.zip',
                    uniqid(self::FIXTURE_TITLE_PREFIX), 'zip'
                );
    }


    private function runFilesToArticles(bool $dryRun = false) : string
    {
        $output = new BufferedOutput();
        $result =
            static::getService(FilesToArticlesCommand::class)
                ->run(new ArrayInput($dryRun ? ['--dry-run' => true] : []), $output);

        $text = $output->fetch();
        $this->assertSame(FilesToArticlesCommand::SUCCESS, $result, mb_substr($text, -3000));

        return $text;
    }


    private function readListFile() : ?string
    {
        $listPath = static::getService(ProjectDir::class)->getVarDirFromFilePath(File::ATTACHED_BUT_UNUSED_FILE_NAME);
        return is_file($listPath) ? (string)file_get_contents($listPath) : null;
    }


    private function readList() : array
    {
        $list = json_decode( (string)$this->readListFile(), true );
        $this->assertIsArray($list, "FilesToArticles must write the list as JSON");

        return $list;
    }


    private function countJunctions(Article $article, File $file) : int
    {
        return (int)static::getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM article_file WHERE article_id = ? AND file_id = ?', [$article->getId(), $file->getId()]
        );
    }


    private function junctionUserId(Article $article, File $file) : int
    {
        return (int)static::getEntityManager()->getConnection()->fetchOne(
            'SELECT user_id FROM article_file WHERE article_id = ? AND file_id = ?', [$article->getId(), $file->getId()]
        );
    }


    /**
     * The command's own words: its section titles (each underlined with dashes) and its counts ("##N## ..."). Not the
     * progress bars, where every article's title goes by, newlines included
     */
    private function commandLines(string $output) : string
    {
        $arrLines = explode(PHP_EOL, $output);

        $arrCommandLines =
            array_filter(
                $arrLines,
                fn(string $line, int $i) => preg_match('/^##\d+##/', $line) === 1 || preg_match('/^-+$/', $arrLines[$i + 1] ?? '') === 1,
                ARRAY_FILTER_USE_BOTH
            );

        return implode(PHP_EOL, $arrCommandLines);
    }
    //</editor-fold>
}
