<?php
namespace App\Controller;

use App\Enum\ImageBuildFormat;
use App\Enum\ImageSize;
use App\Exception\ImageNotFoundException;
use App\Service\Cms\Image;
use App\Service\Factory;
use App\Service\FrontendHelper;
use App\ServiceCollection\Cms\ImageCollection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;


/**
 * @link https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md
 */
class ImageController extends BaseController
{
    const string SECTION_SLUG = "immagini";


    public function __construct(protected Image $image, protected ImageCollection $imageCollection, #[\Override] protected Factory $factory) {}


    #[Route('/' . self::SECTION_SLUG . '/{size<[a-z]+>}/{imageFolderMod}/{slugDashId<[^/]*-[1-9]+[0-9]*>}.{format<[^/]+>}', name: 'app_image')]
    public function index(string $size, string $imageFolderMod, string $slugDashId, string $format) : Response
    {
        $imageSize  = ImageSize::tryFrom($size);
        $image      = $this->loadImageOrNull($slugDashId);

        if( $image === null || $imageSize === null ) {
            return $this->get404Response($imageSize);
        }

        $imageRealUrl = $image->checkRealUrl($imageSize, $imageFolderMod, $slugDashId, $format);
        if( !empty($imageRealUrl) ) {
            return $this->redirect($imageRealUrl, Response::HTTP_MOVED_PERMANENTLY);
        }

        // serve the image in the format requested by the URL. One no image is built in, on an otherwise right address
        // (an old .gif link, a hand-made .bmp): the image as it is served, like any other wrong spelling of its address
        $buildFormat = ImageBuildFormat::tryFrom($format);
        if( $buildFormat === null ) {
            return $this->redirect($image->getUrl($imageSize), Response::HTTP_MOVED_PERMANENTLY);
        }

        Image::setBuildFormat($buildFormat);

        $result = $image->tryPreBuilt($imageSize);
        if($result) {
            return $this->xSendImage($image, $imageSize, '1-tryPreBuilt');
        }

        $image->build($imageSize);

        return $this->xSendImage($image, $imageSize, '99-build');
    }


    protected function loadImageOrNull(string $slugDashId) : ?Image
    {
        try {
            return $this->image->loadBySlugDashId($slugDashId);

        } catch(ImageNotFoundException) {
            return null;
        }
    }


    // an image that doesn't exist, or a size that is none (null): the 404 image, in the size of the URL or else in MED
    protected function get404Response(?ImageSize $size) : Response
    {
        $image404 = $this->imageCollection->get404();

        return
            new Response($image404->getContent($size ?? ImageSize::MED), Response::HTTP_NOT_FOUND, [
                'Content-Type' => $image404->getBuiltImageMimeType()
            ]);
    }


    protected function xSendImage(Image $image, ImageSize $size, string $originHeader) : Response
    {
        $webserverSoftware = $_SERVER['SERVER_SOFTWARE'] ?? '';
        if( stripos( $webserverSoftware, 'nginx') === false ) {

            // the app is NOT running on Nginx => can't use X-Sendfile
            // we are likely in a test, running on Symfony integrated web server
            $response = new Response($image->getContent($size), Response::HTTP_OK, [
                'Content-Type' => $image->getBuiltImageMimeType()
            ]);

            $response->headers->set('x-tli-image', $originHeader . '-no-xsendfile');

            return $response;
        }

        // running on Nginx => use XSendfile

        $response =
            // 📕 the HTTP Status code here is IGNORED by the X-Sendfile location
            new Response('', Response::HTTP_OK, [
                'Content-Type' => $image->getBuiltImageMimeType()
            ]);

        // this doesn't work (it doesn't survive the internal redirect of X-Sendfile)
        $response->headers->set('x-tli-image', $originHeader);

        // https://stackoverflow.com/a/44323940/1204976
        $xSendPath = $image->getXSendPath($size);
        $response->headers->set('X-Accel-Redirect', $xSendPath);

        return $response;
    }


    #[Route('/' . self::SECTION_SLUG . '/{id<[1-9]+[0-9]*>}/{size<[a-z]+>}', name: 'app_image_shorturl')]
    public function shortUrl(string $id, string $size = ImageSize::MAX->value) : Response
    {
        return $this->redirectToRealImage($size, "image-$id");
    }


    #[Route('/' . self::SECTION_SLUG . '/{size<[a-z]+>}/{slugDashId<[^/]*-[1-9]+[0-9]*>}.{format<[^/]+>}', name: 'app_image_legacy_no-folder-mod')]
    public function legacyNoFolderMod(string $size, string $slugDashId) : Response
    {
        return $this->redirectToRealImage($size, $slugDashId);
    }


    #[Route('/' . self::SECTION_SLUG . '/orfane', name: 'app_image_orphans')]
    public function orphans(ImageCollection $images, FrontendHelper $frontendHelper) : Response
    {
        $currentUser = $this->getCurrentUser();

        $count = $currentUser ? $images->loadOrphans()->count() : 0;
        $count = number_format($count, 0, ',', '.');

        return $this->render('image/orphans.html.twig', [
            'metaTitle'         => 'Immagini orfane',
            'activeMenu'        => null,
            'FrontendHelper'    => $frontendHelper,
            'CurrentUser'       => $currentUser,
            'Images'            => $images,
            'num'               => $count,
            'hasAds'            => $this->hasAdsForCurrentUser()
        ]);
    }


    protected function redirectToRealImage(string $size, string $slugDashId) : Response
    {
        $imageSize  = ImageSize::tryFrom($size);
        $image      = $this->loadImageOrNull($slugDashId);

        if( $image === null || $imageSize === null ) {
            return $this->get404Response($imageSize);
        }

        $imageRealUrl =  $image->getUrl($imageSize);
        return $this->redirect($imageRealUrl, Response::HTTP_MOVED_PERMANENTLY);
    }
}
