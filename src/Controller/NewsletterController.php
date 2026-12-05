<?php
namespace App\Controller;

use App\Exception\UserNotFoundException;
use App\Service\Cms\UrlGenerator;
use App\Service\FrontendHelper;
use App\Service\Newsletter as NewsletterService;
use App\Service\User;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use TurboLabIt\Encryptor\EncryptionException;
use TurboLabIt\Encryptor\Encryptor;


/**
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/newsletter.md
 */
class NewsletterController extends BaseController
{
    const string SECTION_SLUG           = "newsletter";

    const int ERROR_BAD_ACCESS_KEY      = 1;
    const int ERROR_USER_NOT_FOUND      = 3;
    const int ERROR_USER_NOT_SUBSCRIBED = 5;
    const int ERROR_USER_IS_SUBSCRIBED  = 7;


    public function __construct(
        protected Encryptor $encryptor, protected User $user, protected EntityManagerInterface $entityManager,
        RequestStack $requestStack, #[\Override] protected FrontendHelper $frontendHelper
    )
    {
        $this->request = $requestStack->getCurrentRequest();
    }


    #[Route('/' . self::SECTION_SLUG, name: 'app_newsletter')]
    public function index() : Response
    {
        $url = $this->frontendHelper->getNewsletterHowToUrl();
        return $this->redirect($url);
    }


    #[Route('/' . self::SECTION_SLUG . '/anteprima', name: 'app_newsletter_preview')]
    public function preview(NewsletterService $newsletter, User $currentUser) : Response
    {
        $countArticles =
            $newsletter
                ->loadContent()
                ->loadRecipients()
                ->countArticles();

        if( $countArticles === 0 && $this->isNotProd() ) {
            $newsletter->loadTestArticles();
        }

        $countTopics = $newsletter->countTopics();
        if( $countTopics === 0 && $this->isNotProd() ) {
            $newsletter->loadTestTopics();
        }

        $entityCurrentUser = $this->getUser();
        $userId = $entityCurrentUser?->getId() ?? User::ID_SYSTEM;
        $user   = $currentUser->load($userId);

        $email =
            $newsletter
                ->buildForOne($user)
                ->getEmail();

        // it carries its reader's unsubscribe link (System's, for whoever isn't logged in): no crawler goes past it
        $response = $this->render( $email->getHtmlTemplate(), $email->getContext() );
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        return $response;
    }


    #[Route('/' . self::SECTION_SLUG . '/open', name: 'app_newsletter_opener')]
    public function opener(NewsletterService $newsletter) : Response
    {
        $goToUrl = $this->request->query->getString("url");

        // reject backslashes, control chars and "@" BEFORE parse_url(). Browsers normalize
        // "\" ➡ "/" and read the part after "@" as the host, but parse_url() disagrees: "https://evil.com\@turbolab.it/"
        // parses to host "turbolab.it" (passes the allowlist below) yet the browser navigates to evil.com. Our own
        // opener URLs are plain internal links — no "@", no backslash, no control chars — so this rejects nothing real.
        if( preg_match('#[\\\\@\x00-\x1F\x7F]#', $goToUrl) ) {
            throw new BadRequestHttpException("Bad redirection URL");
        }

        $host = parse_url($goToUrl, PHP_URL_HOST);
        // prevent open redirection
        if( !in_array($host, UrlGenerator::INTERNAL_DOMAINS) ) {
            throw new BadRequestHttpException("Bad redirection hostname");
        }

        $encryptedUserData = $this->request->query->get("opener");

        try {
            // legacy AES-CBC tokens are refused (allowLegacy defaults to false) — they
            // exposed a padding oracle. Old opener links in already-sent emails no longer decrypt (accepted).
            $arrUserData = $this->encryptor->decrypt($encryptedUserData);

            if( is_array($arrUserData) && !empty($arrUserData["userId"]) ) {
                $newsletter->confirmOpener($arrUserData["userId"]);
            }

        } catch(Exception) {}

        return $this->redirect($goToUrl);
    }


    // GET is the one-click link in the e-mails (and their List-Unsubscribe header); POST is the button on the subscribe page
    #[Route('/' . self::SECTION_SLUG . '/disiscrizione/{encryptedSubscriberData}', name: 'app_newsletter_unsubscribe', methods: ['GET', 'POST'])]
    public function unsubscribe(NewsletterService $newsletter, string $encryptedSubscriberData) : Response
    {
        try {
            // security-audit.md #2: legacy AES-CBC tokens are refused (allowLegacy defaults to false) — they
            // exposed a padding oracle. Old subscribe/unsubscribe links in already-sent emails no longer decrypt.
            $arrDecodedSubscriberData = $this->encryptor->decrypt($encryptedSubscriberData);

        } catch(EncryptionException) {
            return $this->unsubscribeErrorResponse(static::ERROR_BAD_ACCESS_KEY);
        }

        $userId = $arrDecodedSubscriberData["userId"];

        try {
            $this->user->load($userId);

        } catch(UserNotFoundException) {

            return $this->unsubscribeErrorResponse(static::ERROR_USER_NOT_FOUND, $arrDecodedSubscriberData);
        }

        //
        if( $userId == User::ID_SYSTEM ) {
            $this->user->subscribeToNewsletter();
        }

        if( !$this->user->isSubscribedToNewsletter() ) {
            return $this->unsubscribeErrorResponse(static::ERROR_USER_NOT_SUBSCRIBED, $arrDecodedSubscriberData);
        }

        $newsletter->unsubscribeUser($this->user);

        return $this->render('newsletter/unsubscribe.html.twig', [
            "hasAds"            => false,
            "hasAnalytics"      => false,
            "activeMenu"        => 'newsletter',
            "FrontendHelper"    => $this->frontendHelper,
            "User"              => $this->user
        ]);
    }


    protected function unsubscribeErrorResponse(int $errorConstant, ?array $arrDecodedSubscriberData = null) : Response
    {
        return
            $this->render('newsletter/unsubscribe.html.twig', [
                "hasAds"            => false,
                "hasAnalytics"      => false,
                "activeMenu"        => 'newsletter',
                "FrontendHelper"    => $this->frontendHelper,
                "error"             => $errorConstant,
                "SubscriberData"    => $arrDecodedSubscriberData,
                "User"              => $this->user
            ], new Response(null, Response::HTTP_BAD_REQUEST));
    }


    // POST only, the button on the unsubscribe page: with a link there, crawlers went back and forth between the two
    // pages, each with a fresh token, on the System tokens the preview gives anonymous visitors: up to 110,000 requests
    // a day from 2026-10-14 at least, which changed nothing (System's flag is never saved) but loaded the server
    // (docs/newsletter.md)
    #[Route('/' . self::SECTION_SLUG . '/iscrizione/{encryptedSubscriberData}', name: 'app_newsletter_subscribe', methods: ['POST'])]
    public function subscribe(string $encryptedSubscriberData) : Response
    {
        try {
            // security-audit.md #2: legacy AES-CBC tokens are refused (allowLegacy defaults to false) — they
            // exposed a padding oracle. Old subscribe/unsubscribe links in already-sent emails no longer decrypt.
            $arrDecodedSubscriberData = $this->encryptor->decrypt($encryptedSubscriberData);

        } catch(EncryptionException) {
            return $this->subscribeErrorResponse(static::ERROR_BAD_ACCESS_KEY);
        }

        $userId = $arrDecodedSubscriberData["userId"];

        try {
            $this->user->load($userId);
        } catch(UserNotFoundException) {
            return $this->subscribeErrorResponse(static::ERROR_USER_NOT_FOUND, $arrDecodedSubscriberData);
        }

        //
        if( $userId == User::ID_SYSTEM ) {
            $this->user->unsubscribeFromNewsletter();
        }


        if( $this->user->isSubscribedToNewsletter() ) {
            return $this->subscribeErrorResponse(static::ERROR_USER_IS_SUBSCRIBED, $arrDecodedSubscriberData);
        }

        $this->user->subscribeToNewsletter();

        //
        if( $userId == User::ID_SYSTEM ) {
            $this->user->unsubscribeFromNewsletter();
        }

        $this->entityManager->flush();

        return $this->render('newsletter/subscribe.html.twig', [
            "hasAds"            => false,
            "hasAnalytics"      => false,
            "activeMenu"        => 'newsletter',
            "FrontendHelper"    => $this->frontendHelper,
            "User"              => $this->user
        ]);
    }


    protected function subscribeErrorResponse(int $errorConstant, ?array $arrDecodedSubscriberData = null) : Response
    {
        return
            $this->render('newsletter/subscribe.html.twig', [
                "hasAds"            => false,
                "hasAnalytics"      => false,
                "activeMenu"        => 'newsletter',
                "FrontendHelper"    => $this->frontendHelper,
                "error"             => $errorConstant,
                "SubscriberData"    => $arrDecodedSubscriberData,
                "User"              => $this->user
            ], new Response(null, Response::HTTP_BAD_REQUEST));
    }
}
