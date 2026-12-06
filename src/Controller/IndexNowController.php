<?php
namespace App\Controller;

use App\Service\IndexNow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;


/**
 * The key file of IndexNow (App\Service\IndexNow): the engines read it at the keyLocation of each submission, and must
 * find there the key itself. Any other key answers 404
 */
class IndexNowController extends AbstractController
{
    #[Route('/{key}.txt', name: 'app_indexnow_key', requirements: ['key' => '[0-9a-f]{64}'], methods: ['GET', 'HEAD'])]
    public function key(string $key, IndexNow $indexNow) : Response
    {
        if( !hash_equals($indexNow->getKey(), $key) ) {
            throw new NotFoundHttpException();
        }

        return new Response($key, Response::HTTP_OK, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            // a file for the engines, not a page for their results
            'X-Robots-Tag'  => 'noindex'
        ]);
    }
}
