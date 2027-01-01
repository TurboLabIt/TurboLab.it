<?php
namespace App\Tests\Editor;

use App\Entity\Cms\File as FileEntity;
use App\Entity\Cms\Image as ImageEntity;
use App\Enum\ArticleFormat;
use App\Service\User;
use App\Tests\BaseT;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;


/**
 * The article editor's endpoints, called as their JavaScript calls them by whoever is logged in (loginBrowserAs()), on
 * drafts of the tester, a plain registered user. What a test creates has a title that starts with its TITLE_PREFIX:
 * tearDown() finds it by that, since an endpoint that fails after saving answers with no ID.
 *
 * No e-mail leaves the box: Symfony's null transport takes them, and getMailerMessages() still reads them
 */
abstract class EditorEndpointBaseT extends BaseT
{
    protected const string TITLE_PREFIX = '';

    // a 1x1 PNG. What follows the end of the image makes each upload a file of its own: the same content is reused
    private const string PNG =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    // TITLE_PREFIX, then this test's own part: what a run stopped halfway left behind is never counted
    private string $titlePrefix;
    private array $arrTmpFiles = [];
    private string $mailerDsn;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();
        $this->titlePrefix  = uniqid(static::TITLE_PREFIX) . '-';
        $this->mailerDsn    = $_ENV['MAILER_DSN'];
        $_ENV['MAILER_DSN'] = $_SERVER['MAILER_DSN'] = 'null://null';
    }


    #[\Override]
    protected function tearDown() : void
    {
        // a request that breaks a UNIQUE index closes the entity manager of its kernel
        static::ensureKernelShutdown();
        $em = static::getEntityManager();

        static::deleteTestArticles(static::TITLE_PREFIX);

        // with their files on disk
        foreach( $this->findIdsByTitlePrefix('file', static::TITLE_PREFIX) as $fileId ) {
            static::getFactory()->createFileEditor( $em->find(FileEntity::class, $fileId) )->delete();
        }

        foreach( $this->findIdsByTitlePrefix('image', static::TITLE_PREFIX) as $imageId ) {
            static::getFactory()->createImageEditor( $em->find(ImageEntity::class, $imageId) )->delete();
        }

        foreach( $this->findIdsByTitlePrefix('tag', static::TITLE_PREFIX) as $tagId ) {

            $this->getConnection()->executeStatement("DELETE FROM tag_author WHERE tag_id = ?", [$tagId]);
            $this->getConnection()->executeStatement("DELETE FROM tag WHERE id = ?", [$tagId]);
        }

        array_map(unlink(...), array_filter($this->arrTmpFiles, file_exists(...)));

        $_ENV['MAILER_DSN'] = $_SERVER['MAILER_DSN'] = $this->mailerDsn;
        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🕸️ Requests ***">
    protected function call(string $method, string $route, array $arrUrlParams, array $arrData = [], array $arrFiles = []) : Response
    {
        static::$client->request($method, $this->generateUrl($route, $arrUrlParams), $arrData, $arrFiles);
        return static::$client->getResponse();
    }


    protected function callOk(string $method, string $route, array $arrUrlParams, array $arrData = [], array $arrFiles = []) : string
    {
        $response = $this->call($method, $route, $arrUrlParams, $arrData, $arrFiles);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), "$route: " . mb_substr((string)$response->getContent(), 0, 300));
        return (string)$response->getContent();
    }


    // the editor's status bar shows the text of the answer to the author
    protected function assertRefused(int $expectedStatusCode, string $expectedText, Response $response, string $what = '') : void
    {
        $this->assertSame($expectedStatusCode, $response->getStatusCode(), "$what: " . mb_substr((string)$response->getContent(), 0, 300));
        $this->assertStringContainsString($expectedText, (string)$response->getContent(), $what);
    }


    /** the one e-mail the last request sent, after checking who gets it: users' IDs, whoever did it in Cc */
    protected function getTheOnlyEmail(array $arrExpectedToUserIds, int $expectedCcUserId) : TemplatedEmail
    {
        $arrEmails = static::getMailerMessages();
        $this->assertCount(1, $arrEmails);

        $email = $arrEmails[0];
        $this->assertInstanceOf(TemplatedEmail::class, $email);

        $fxAddresses = fn(array $arrRecipients) => array_map(fn($recipient) => $recipient->getAddress(), $arrRecipients);
        $this->assertEqualsCanonicalizing($this->getEmailAddresses($arrExpectedToUserIds), $fxAddresses($email->getTo()));
        $this->assertSame($this->getEmailAddresses([$expectedCcUserId]), $fxAddresses($email->getCc()));

        return $email;
    }


    private function getEmailAddresses(array $arrUserIds) : array
    {
        return $this->getConnection()->fetchFirstColumn(
            "SELECT user_email FROM " . $this->forumTable('users') . " WHERE user_id IN (?)",
            [$arrUserIds], [ArrayParameterType::INTEGER]
        );
    }


    protected function buildTextUpload(string $content) : UploadedFile { return $this->buildUpload($content, 'prova.txt'); }


    // the title of an image is its file's name
    protected function buildImageUpload(string $title) : UploadedFile
    {
        return $this->buildUpload(base64_decode(self::PNG) . $title, "$title.png");
    }


    private function buildUpload(string $content, string $fileName) : UploadedFile
    {
        $path = $this->arrTmpFiles[] = (string)tempnam(sys_get_temp_dir(), 'tli_test_editor_');
        file_put_contents($path, $content);
        return new UploadedFile($path, $fileName, null, null, true);
    }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 👷 Fixtures and what is stored ***">
    protected function buildTitle() : string { return uniqid($this->titlePrefix); }


    protected function createDraft(int $authorId = User::ID_TESTER) : int
    {
        return
            static::getFactory()->createArticleEditor()
                ->setTitle( $this->buildTitle() )
                ->setFormat(ArticleFormat::ARTICLE)
                ->addAuthor( static::getUser($authorId) )
                ->save()->getId();
    }


    /** the values of one column of a junction table (article_author, article_file...), for one article */
    protected function getLinkedIds(string $junctionTable, string $column, int $articleId) : array
    {
        return array_map(intval(...),
            $this->getConnection()->fetchFirstColumn(
                "SELECT `$column` FROM `$junctionTable` WHERE article_id = ? ORDER BY `$column`", [$articleId]
            )
        );
    }


    protected function isStored(string $table, int $id) : bool
    {
        return (bool)$this->getConnection()->fetchOne("SELECT COUNT(1) FROM `$table` WHERE id = ?", [$id]);
    }


    /** the Downloads (file), images or tags this test has created */
    protected function findCreated(string $table) : array { return $this->findIdsByTitlePrefix($table, $this->titlePrefix); }


    private function findIdsByTitlePrefix(string $table, string $prefix) : array
    {
        return array_map(intval(...),
            $this->getConnection()->fetchFirstColumn("SELECT id FROM `$table` WHERE title LIKE ?", [$prefix . '%'])
        );
    }


    protected function getConnection() : Connection { return static::getEntityManager()->getConnection(); }

    protected function forumTable(string $table) : string { return $_ENV["APP_FORUM_DB_NAME"] . ".phpbb_$table"; }
    //</editor-fold>
}
