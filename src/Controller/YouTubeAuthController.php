<?php
namespace App\Controller;

use App\Entity\PhpBB\User as UserEntity;
use App\Exception\YouTubeException;
use App\Service\YouTubeChannelApi;
use App\Service\YouTubeOAuth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


/**
 * An administrator lets the site read the YouTube channel as its owner does, for the videos scheduled on YouTube that the
 * calendar shows. Done once: see YouTubeOAuth
 *
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md
 */
class YouTubeAuthController extends BaseController
{
    // ties Google's answer to the administrator who asked for it: without it, a link could make the site take the
    // authorization of someone else's account
    const string SESSION_KEY_STATE = 'youtube_oauth_state';


    #[Route('/setup/youtube/auth/', name: 'app_youtube_auth')]
    public function start(YouTubeOAuth $oAuth) : Response
    {
        $this->denyAccessUnlessGranted(UserEntity::ROLE_ADMIN);

        if( !$oAuth->isConfigured() ) {

            return $this->textErrorResponse( new BadRequestHttpException(
                "Mancano APP_YOUTUBE_OAUTH_CLIENT_ID e APP_YOUTUBE_OAUTH_CLIENT_SECRET: vedi docs/youtube.md"
            ));
        }

        $state = bin2hex( random_bytes(32) );
        $this->request->getSession()->set(static::SESSION_KEY_STATE, $state);

        return $this->redirect( $oAuth->getAuthUrl($this->getReturnToUrl(), $state) );
    }


    #[Route('/setup/youtube/auth/code-return-to/', name: 'app_youtube_auth_code-return-to')]
    public function codeReturnTo(YouTubeOAuth $oAuth, YouTubeChannelApi $youTube) : Response
    {
        $this->denyAccessUnlessGranted(UserEntity::ROLE_ADMIN);

        // good for one answer only
        $expectedState = $this->request->getSession()->remove(static::SESSION_KEY_STATE);

        try {
            if(
                !is_string($expectedState) || $expectedState === '' ||
                !hash_equals($expectedState, $this->request->query->getString('state'))
            ) {
                throw new BadRequestHttpException("Autorizzazione scaduta o non partita da qui: ricomincia da /setup/youtube/auth/");
            }

            $code = $this->request->query->getString('code');
            if( $code === '' ) {
                throw new BadRequestHttpException("Google non ha dato l'autorizzazione: " . $this->request->query->getString('error'));
            }

            $oAuth->authorize($code, $this->getReturnToUrl());

        } catch(BadRequestHttpException|YouTubeException $ex) {
            return $this->textErrorResponse($ex);
        }

        // the list in cache has no scheduled videos: the calendar shows them at once
        $youTube->forgetAllVideos();

        return $this->redirectToRoute('app_calendar');
    }


    // Google wants the same address both times, one of those registered for the OAuth client
    protected function getReturnToUrl() : string
    {
        return $this->generateUrl('app_youtube_auth_code-return-to', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
