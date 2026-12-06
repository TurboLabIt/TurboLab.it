<?php
namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;


/**
 * What answers under these paths never belongs in a search engine's results: the Downloads (readers reach them from
 * their articles), the endpoints the pages and the editor call, and /editor/, TLI1's editor, where only a 404 is left.
 * Files sent through X-Sendfile keep it because nginx sends it again (config/custom/nginx.conf). The special pages under
 * /ajax/ (login, logout, comments) aren't Symfony's: their own start sends it (public/special-pages/includes/00_begin.php)
 */
class NoindexListener
{
    const array PATH_PREFIXES = ['/ajax/', '/editor/', '/scarica/'];


    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onKernelResponse(ResponseEvent $event) : void
    {
        $response = $event->getResponse();
        if( !$event->isMainRequest() || $response->headers->has('X-Robots-Tag') ) {
            return;
        }

        $path = $event->getRequest()->getPathInfo();
        foreach(static::PATH_PREFIXES as $prefix) {

            if( str_starts_with($path, $prefix) ) {

                $response->headers->set('X-Robots-Tag', 'noindex');
                return;
            }
        }
    }
}
