<?php
namespace App\Tests\ZZ_Commands;

use App\Command\SitemapGeneratorCommand;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use App\Service\Cms\Tag;
use App\Service\Newsletter;
use App\Service\User;
use App\Tests\BaseT;
use DateTimeImmutable;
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

        $this->runSitemapGeneratorDry();

        $this->assertSame(
            $arrBefore, array_map($this->describeDir(...), $arrRealRunDirs),
            "A dry run must not touch var/sitemaps/ or var/sitemaps_new/"
        );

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

            // it lists pages: a fragment (#p123, in the site's links to the forum's topics until 2026-12-06) isn't one
            $xml = (string)gzdecode( (string)file_get_contents($this->dryRunDir . $fileName) );
            $this->assertStringContainsString('<loc>', $xml, "Failing file: $fileName");
            $this->assertStringNotContainsString('#', $xml, "Failing file: $fileName");
        }
    }


    /**
     * Of the tags, the sitemap lists only the ones whose page a search engine can index: a replaced tag's answers a 301,
     * and one with no article to list says noindex. Until 2026-12-06 it listed them all.
     *
     * The test's own tags are rows in a transaction that tearDown() rolls back: the command reads through the same
     * connection, and the other ParaTest workers never see them. So are their articles: an ArticleEditor would also
     * index them in Meilisearch, which the rollback doesn't reach
     */
    public function testTheSitemapListsOnlyTheTagsWhosePageCanBeIndexed() : void
    {
        static::getEntityManager()->getConnection()->beginTransaction();

        $listedTagId    = $this->createTag(PublishingStatus::PUBLISHED);
        $arrOtherTagIds = [
            'replaced by another'           => $this->createTag(PublishingStatus::PUBLISHED, replacementId: $listedTagId),
            'with an article due later'     => $this->createTag(PublishingStatus::PUBLISHED, '+1 day'),
            'with an article in review'     => $this->createTag(PublishingStatus::READY_FOR_REVIEW),
            'with a draft'                  => $this->createTag(PublishingStatus::DRAFT),
            'with a blocked article'        => $this->createTag(PublishingStatus::KO),
            'without articles'              => $this->createTag(),
            // TagTest::testNoArticlesTag() reads its page's noindex
            'without articles, a real one'  => Tag::ID_TEST_NO_ARTICLES
        ];

        $arrTagIds = $this->getTagIdsFromSitemap( $this->runSitemapGeneratorDry() );

        $this->assertContains(Tag::ID_WINDOWS, $arrTagIds);
        $this->assertContains($listedTagId, $arrTagIds, "The sitemap must list a tag with an article that is out");

        foreach($arrOtherTagIds as $which => $tagId) {
            $this->assertNotContains($tagId, $arrTagIds, "The sitemap must not list a tag $which");
        }
    }


    /** SeoNewsTest reads the noindex of a newsletter's page, and that the guide with the same tag doesn't have it */
    public function testTheSitemapListsTheArticlesButNotTheNewsletters() : void
    {
        $arrNewsletterIds =
            static::getEntityManager()->getConnection()
                ->fetchFirstColumn('SELECT id FROM article WHERE title LIKE ?', [Newsletter::TITLE . '%']);
        $this->assertNotEmpty($arrNewsletterIds, 'No newsletter on the site in this database');

        $arrArticleIds = $this->getArticleIdsFromSitemap( $this->runSitemapGeneratorDry() );

        $this->assertContains(Article::ID_QUALITY_TEST, $arrArticleIds);
        $this->assertContains(Article::ID_NEWSLETTER, $arrArticleIds, "The guide to the newsletter isn't a newsletter");
        $this->assertSame([], array_values( array_intersect($arrNewsletterIds, $arrArticleIds) ), "The sitemap must not list a newsletter");
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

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


    /** A new tag, on an article of its own with that status and date when it's given a status: its ID */
    private function createTag(?PublishingStatus $articleStatus = null, string $articleDate = '-1 day', ?int $replacementId = null) : int
    {
        $connection = static::getEntityManager()->getConnection();
        $title      = 'tlisitemaptest' . bin2hex( random_bytes(6) );
        // PHP's own time, not Symfony's clock: the query compares the article's date with MySQL's clock
        $getDate    = fn(string $date) => new DateTimeImmutable($date)->format('Y-m-d H:i:s');
        $arrDates   = ['created_at' => $getDate('now'), 'updated_at' => $getDate('now')];

        $connection->insert('tag', ['title' => $title, 'replacement_id' => $replacementId] + $arrDates);
        $tagId = (int)$connection->lastInsertId();

        if( $articleStatus === null ) {
            return $tagId;
        }

        $connection->insert('article', [
            'title'             => $title,
            'format'            => ArticleFormat::NEWS->value,
            'publishing_status' => $articleStatus->value,
            'published_at'      => $getDate($articleDate)
        ] + $arrDates);

        $connection->insert('article_tag', [
            'article_id' => (int)$connection->lastInsertId(), 'tag_id' => $tagId, 'user_id' => User::ID_SYSTEM
        ] + $arrDates);

        return $tagId;
    }


    // one segment ending with the ID: in an article's address it's followed by the article's own
    private function getTagIdsFromSitemap(string $dir) : array { return $this->getIdsFromSitemap($dir, '#^/[^/]+-(\d+)$#'); }

    private function getArticleIdsFromSitemap(string $dir) : array { return $this->getIdsFromSitemap($dir, '#^/[^/]+-\d+/[^/]+-(\d+)$#'); }


    private function getIdsFromSitemap(string $dir, string $pathPattern) : array
    {
        $arrIds = [];
        foreach( glob($dir . 'site_*.xml.gz') ?: [] as $filePath ) {

            $doc = new DOMDocument();
            $this->assertTrue( $doc->loadXML( (string)gzdecode( (string)file_get_contents($filePath) ) ), "Failing file: $filePath" );

            foreach($doc->getElementsByTagName('loc') as $loc) {

                if( preg_match($pathPattern, (string)parse_url($loc->textContent, PHP_URL_PATH), $arrMatches) === 1 ) {
                    $arrIds[] = (int)$arrMatches[1];
                }
            }
        }

        return $arrIds;
    }


    /** the folder it built the sitemap in */
    private function runSitemapGeneratorDry() : string
    {
        $output = $this->runSitemapGenerator(['--dry-run' => true]);
        $this->assertSame(1, preg_match('/Built in ##([^#]+)##/', $output, $arrMatches), "A dry run must print where it built");

        return $this->dryRunDir = $arrMatches[1];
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
