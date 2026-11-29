<?php
namespace App\Controller\Editor;

use App\Enum\WatermarkPosition;
use App\Service\Cms\ImageEditor;
use App\Service\Sentinel\ImageSentinel;
use App\ServiceCollection\Cms\ImageEditorCollection;
use Error;
use Exception;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;


class ArticleImageGallery extends ArticleEditBaseController
{
    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/images/upload', name: 'app_article_edit_images-upload', methods: ['POST'])]
    public function upload(int $articleId) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);

            $uploadedImages = $this->request->files->get('images', []);

            $currentUserAsAuthor = $this->sentinel->getCurrentUserAsAuthor();

            $images =
                new ImageEditorCollection($this->factory)
                    ->setFromUpload($uploadedImages, $currentUserAsAuthor);

            $this->articleEditor->addImages($images, $currentUserAsAuthor);

            // there is no need to save() the article here
            $this->factory->getEntityManager()->flush();

            return $this->render('article/editor/images.html.twig', [
                'Images'    => $images,
                'Article'   => $this->articleEditor
            ]);

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/images/{imageId<[1-9]+[0-9]*>}/watermark/{watermarkPosition<[0-9]>}', name: 'app_article_edit_images-watermark', methods: ['POST'])]
    public function watermark(int $articleId, int $imageId, int $watermarkPosition, ImageEditor $image, ImageSentinel $sentinel) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);

            $image->load($imageId);
            if( $image->getWatermarkPosition()->value === $watermarkPosition ) {
                return new Response('La posizione del watermark è già quella desiderata. Nessuna modifica necessaria');
            }

            $sentinel
                ->setImage($image)
                ->enforceCanEdit();

            // after the Sentinel, as the setter's check always was: an unknown position from someone who can't edit
            // the image is still a 403
            $image
                ->setWatermarkPosition( WatermarkPosition::fromInput($watermarkPosition) )
                ->save();

            return new Response('OK');

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/images/delete/{imageId<[1-9]+[0-9]*>}', name: 'app_article_edit_images-delete', methods: ['DELETE'])]
    public function delete(int $articleId, int $imageId, ImageEditor $image, ImageSentinel $sentinel) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);

            $image->load($imageId);
            $sentinel
                ->setImage($image)
                ->enforceCanDelete();

            $image->delete();

            return new Response('OK');

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }
}
