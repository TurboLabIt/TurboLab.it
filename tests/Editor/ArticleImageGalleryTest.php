<?php
namespace App\Tests\Editor;

use App\Enum\WatermarkPosition;
use App\Service\User;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;


/**
 * The images of the article editor, as its gallery uploads and deletes them (article-edit-images-gallery.js): they are
 * deleted for good, file included, so only who uploaded one and the staff can do it, not even a co-author of the article.
 */
class ArticleImageGalleryTest extends EditorEndpointBaseT
{
    protected const string TITLE_PREFIX = 'tli-test-image-gallery-';


    public function testAnAuthorUploadsAnImageAndDeletesIt() : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs(User::ID_TESTER);

        [$imageId, $deleteUrl] = $this->upload($articleId);
        $this->assertSame([$imageId], $this->getLinkedIds('article_image', 'image_id', $articleId));
        $filePath = $this->getFilePath($imageId);
        $this->assertFileExists($filePath);

        // the gallery's trash can calls the address the upload answered
        static::$client->request('DELETE', $deleteUrl);
        $this->assertResponseIsSuccessful();
        $this->assertFalse($this->isStored('image', $imageId));
        $this->assertFileDoesNotExist($filePath);
    }


    public function testUploadingTheSameImageAgainReusesIt() : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs(User::ID_TESTER);

        $title      = $this->buildTitle();
        [$firstId]  = $this->upload($articleId, $title);
        [$secondId] = $this->upload($articleId, $title);

        $this->assertSame($firstId, $secondId);
        $this->assertSame([$firstId], $this->findCreated('image'));
        $this->assertSame([$firstId], $this->getLinkedIds('article_image', 'image_id', $articleId));
    }


    public function testACoAuthorLeavesTheImagesOfTheOthersAlone() : void
    {
        $articleId  = $this->createDraft();
        $coAuthorId = $this->findRegisteredUserId();

        $this->loginBrowserAs(User::ID_TESTER);
        [$imageId]  = $this->upload($articleId);
        $filePath   = $this->getFilePath($imageId);
        $this->setWatermark($articleId, $imageId, WatermarkPosition::TOP_LEFT);
        $this->callOk('POST', 'app_article_edit_authors_submit', ['articleId' => $articleId], ['authors' => [User::ID_TESTER, $coAuthorId]]);

        $this->loginBrowserAs($coAuthorId);

        // one of their own, in the same article
        $this->upload($articleId);

        $this->assertRefused(
            Response::HTTP_FORBIDDEN, 'Non hai i permessi per eliminare questa immagine',
            $this->call('DELETE', 'app_article_edit_images-delete', ['articleId' => $articleId, 'imageId' => $imageId])
        );
        $this->assertRefused(
            Response::HTTP_FORBIDDEN, 'Non hai i permessi per modificare questa immagine',
            $this->setWatermark($articleId, $imageId, WatermarkPosition::DISABLED)
        );

        $this->assertFileExists($filePath);
        $this->assertSame(
            WatermarkPosition::TOP_LEFT->value,
            $this->getConnection()->fetchOne("SELECT watermark_position FROM image WHERE id = ?", [$imageId])
        );
    }


    public function testNobodyAddsImagesToSomebodyElsesArticle() : void
    {
        $articleId = $this->createDraft();
        $this->loginBrowserAs( $this->findRegisteredUserId() );

        $response =
            $this->call(
                'POST', 'app_article_edit_images-upload', ['articleId' => $articleId], [],
                ['images' => [$this->buildImageUpload( $this->buildTitle() )]]
            );

        $this->assertRefused(Response::HTTP_FORBIDDEN, 'Non hai i permessi per modificare questo articolo', $response);
        $this->assertSame([], $this->findCreated('image'));
    }


    /** the ID of the new image and the address that deletes it, from the HTML the gallery shows */
    private function upload(int $articleId, ?string $title = null) : array
    {
        $title ??= $this->buildTitle();

        $html =
            $this->callOk(
                'POST', 'app_article_edit_images-upload', ['articleId' => $articleId], [],
                ['images' => [$this->buildImageUpload($title)]]
            );

        $image = new Crawler($html)->filter('img[data-delete-url]');
        $this->assertCount(1, $image);
        $this->assertStringContainsString($title, (string)$image->attr('alt'));

        $deleteUrl = (string)$image->attr('data-delete-url');
        return [(int)basename($deleteUrl), $deleteUrl];
    }


    private function setWatermark(int $articleId, int $imageId, WatermarkPosition $position) : Response
    {
        return $this->call(
            'POST', 'app_article_edit_images-watermark',
            ['articleId' => $articleId, 'imageId' => $imageId, 'watermarkPosition' => $position->value]
        );
    }


    private function getFilePath(int $imageId) : string
    {
        return static::getFactory()->createImage()->load($imageId)->getOriginalFilePath();
    }
}
