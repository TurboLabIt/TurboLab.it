<?php
namespace App\Tests\Editor;

use App\Service\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;


/**
 * An upload that PHP refuses (bigger than upload_max_filesize, or stopped halfway) reaches Symfony without a file on
 * disk. The code went on reading it, and the author got PHP's own error, in English: "Path must not be empty".
 *
 * @see \App\Trait\UploadableFileTrait::enforceUploadSucceeded()
 */
class UploadRefusedByPhpTest extends EditorEndpointBaseT
{
    protected const string TITLE_PREFIX = 'tli-test-upload-refused-';


    public static function refusalProvider() : array
    {
        return [
            'over the size limit'   => [UPLOAD_ERR_INI_SIZE, 'Il file è troppo grande: il massimo è '],
            'stopped halfway'       => [UPLOAD_ERR_PARTIAL, 'Il file non è stato caricato correttamente. Riprova']
        ];
    }


    #[DataProvider('refusalProvider')]
    public function testANewDownload(int $uploadError, string $expectedText) : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs(User::ID_TESTER);

        $response =
            $this->call(
                'POST', 'app_file_edit-upload_from_modal', ['articleId' => $articleId],
                ['title' => $this->buildTitle()], ['files' => [$this->buildRefusedUpload('prova.zip', $uploadError)]]
            );

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, $expectedText, $response);
        $this->assertSame([], $this->findCreated('file'));
        $this->assertSame([], $this->getLinkedIds('article_file', 'file_id', $articleId));
    }


    #[DataProvider('refusalProvider')]
    public function testADownloadsNewVersionLeavesTheOldOne(int $uploadError, string $expectedText) : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs(User::ID_TESTER);

        $content = uniqid('versione 1: ');
        $fileId  =
            json_decode(
                $this->callOk(
                    'POST', 'app_file_edit-upload_from_modal', ['articleId' => $articleId],
                    ['title' => $this->buildTitle()], ['files' => [$this->buildTextUpload($content)]]
                )
            )->id;

        $response =
            $this->call(
                'POST', 'app_file_edit-replace', ['fileId' => $fileId, 'articleId' => $articleId], [],
                ['files' => [$this->buildRefusedUpload('prova.zip', $uploadError)]]
            );

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, $expectedText, $response);
        $this->assertSame($content, $this->callOk('GET', 'app_file', ['fileId' => $fileId]));
    }


    #[DataProvider('refusalProvider')]
    public function testAnImage(int $uploadError, string $expectedText) : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs(User::ID_TESTER);

        $response =
            $this->call(
                'POST', 'app_article_edit_images-upload', ['articleId' => $articleId], [],
                ['images' => [$this->buildRefusedUpload($this->buildTitle() . '.png', $uploadError)]]
            );

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, $expectedText, $response);
        $this->assertSame([], $this->findCreated('image'));
        $this->assertSame([], $this->getLinkedIds('article_image', 'image_id', $articleId));
    }


    private function buildRefusedUpload(string $fileName, int $uploadError) : UploadedFile
    {
        return new UploadedFile('', $fileName, null, $uploadError, true);
    }
}
