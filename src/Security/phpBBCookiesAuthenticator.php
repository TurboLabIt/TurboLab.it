<?php
namespace App\Security;

use App\Entity\PhpBB\User;
use App\Repository\PhpBB\UserRepository;
use App\Trait\phpBBCookiesAuthenticatorTrait;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;


/**
 * @link https://github.com/TurboLabIt/TurboLab.it/tree/main/docs/users.md
 */
class phpBBCookiesAuthenticator extends AbstractAuthenticator
{
    use phpBBCookiesAuthenticatorTrait;

    public function __construct(protected Security $security, protected UserRepository $userRepository, protected HttpClientInterface $httpClient, protected UrlGeneratorInterface $urlGenerator) {}


    #[\Override]
    public function supports(Request $request) : ?bool
    {
        $route = $request->attributes->get('_route');

        return !in_array($route, static::AUTH_IGNORED_ROUTES);
    }


    /**
     * The login the phpBB cookies carry, as the site reads them: "sid" and "u" (a positive int) always, "k" when it is
     * a "remember me" login. null when they can't be a login
     */
    protected function readPhpBBLoginCookies(Request $request) : ?array
    {
        $arrLoginData = [];
        foreach(["sid", "u", 'k'] as $oneCookieName) {

            $value = trim( $request->cookies->get(self::COOKIE_BASENAME_PHPBB . $oneCookieName) ?? '' );
            if( empty($value) || $value == 1 ) {
                continue;
            }

            $arrLoginData[$oneCookieName] = $value;
        }

        // no "sid" cookie, no login, as for phpBB: its session_begin() ignores "u" and "k" without one
        if( empty($arrLoginData["sid"]) || empty($arrLoginData["u"]) ) {
            return null;
        }

        // "u" is a phpBB user_id later fed to int-typed repository methods; a non-numeric or
        // out-of-range value would raise an uncaught TypeError ➡ 500 on nearly every route.
        // Validate it as a real positive int here and
        // treat a malformed id as "no login data", so the request falls back to anonymous.
        $userId = filter_var($arrLoginData["u"], FILTER_VALIDATE_INT);
        if( $userId === false || $userId < 1 ) {
            return null;
        }

        $arrLoginData["u"] = $userId;

        return $arrLoginData;
    }


    protected function getUserFromPhpBBCookies(Request $request) : ?User
    {
        $arrLoginData = $this->readPhpBBLoginCookies($request);
        if( $arrLoginData === null ) {

            $this->removeNoRememberMeCookie();
            return null;
        }

        // "remember me" flow: the user ID and the autologin key are the login, as for phpBB. The "sid" is never
        // looked up: it may name a session phpBB's garbage collection has already deleted, and the forum then makes a
        // new one from the key
        if( !empty($arrLoginData["k"]) ) {
            return $this->userRepository->findOneByUserIdAndAutologinKey($arrLoginData["u"], $arrLoginData["k"]);
        }


        // "no-remember me" workaround flow
        $arrFallbackCookie = $this->getNoRememberMeCookie();
        if(
            empty($arrFallbackCookie) ||
            $arrLoginData["sid"] != $arrFallbackCookie["session_id"] ||
            $arrLoginData["u"] != $arrFallbackCookie["id"]
        ) {
            $this->removeNoRememberMeCookie();
            return null;
        }

        $user = $this->userRepository->findOneByUserSid($arrFallbackCookie["id"], $arrFallbackCookie["session_id"]);

        return empty($user) ? null : $user;
    }


    #[\Override]
    public function authenticate(Request $request) : Passport
    {
        /**
         * re-using symfony current user doesn't work bc
         * it wouldn't detect a logout started from phpBB
         * $user = $this->security->getUser();
         */

        $user = $this->getUserFromPhpBBCookies($request);
        if( empty($user) ) {
            throw new AuthenticationException("No login data from phpBB cookies");
        }

        $userIdentifier = $user->getUserIdentifier();
        $badge = new UserBadge($userIdentifier, fn() => $user);

        return new SelfValidatingPassport($badge);
    }


    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName) : ?Response
    {
        // on success, let the request continue
        return null;
    }


    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception) : ?Response
    {
        $currentUser = $this->security->getUser();
        if( !empty($currentUser) ) {
            $this->security->logout(false);
        }

        // let the request continue
        return null;
    }


    #[AsEventListener(event: LogoutEvent::class)]
    public function onLogout(LogoutEvent $event) : void
    {
        // 1) destroy the phpBB session server-side (DB); 2) clear the client cookies
        $this->killPhpBBSessionServerSide($event->getRequest());
        $this->removeAllCookies();
    }


    /**
     * Calls the logout special page (which bootstraps phpBB and runs session_kill()) over HTTP,
     * forwarding the current request's cookies, so phpBB destroys the session row in the DB and,
     * for a "remember me" login, its autologin key.
     * Best-effort: on failure the session still expires on its own (session_length / M1). A "remember me" key
     * doesn't while the board's max_autologin_time is 0: it stays until phpBB deletes it, e.g. on a password change.
     */
    protected function killPhpBBSessionServerSide(Request $request) : void
    {
        $cookieHeader = $_SERVER['HTTP_COOKIE'] ?? '';
        if( empty($cookieHeader) ) {
            return;
        }

        $this->postToLogoutSpecialPage($request, $cookieHeader);

        // phpBB reads the same cookies its own way: when the "sid" names a live session it never looks at the key, and
        // its input filter can change a value the site took as it was. It then finds nobody to log out, and the
        // "remember me" key the site logged in with would outlive the logout. So, while that key still logs in, the
        // site asks again with cookies of its own making: the user ID, the key and a "sid" that names no session.
        // It is what phpBB gets once its garbage collection has deleted a session: it makes a new one from the key,
        // and session_kill() deletes both
        $arrLoginData = $this->readPhpBBLoginCookies($request);
        if(
            empty($arrLoginData["k"]) ||
            $this->userRepository->findOneByUserIdAndAutologinKey($arrLoginData["u"], $arrLoginData["k"]) === null
        ) {
            return;
        }

        $cookieBasename = self::COOKIE_BASENAME_PHPBB;
        $this->postToLogoutSpecialPage(
            $request,
            $cookieBasename . 'u=' . $arrLoginData["u"] . '; ' .
            $cookieBasename . 'k=' . rawurlencode($arrLoginData["k"]) . '; ' .
            $cookieBasename . 'sid=' . bin2hex(random_bytes(16))
        );
    }


    protected function postToLogoutSpecialPage(Request $request, string $cookieHeader) : void
    {
        $endpoint = $this->urlGenerator->generate('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL) . 'ajax/logout/';

        try {
            $this->httpClient
                ->request('POST', $endpoint, [
                    'headers' => [
                        'Cookie'        => $cookieHeader,
                        // phpBB runs with browser_check=1: forward the user's UA so session_begin() accepts the session
                        'User-Agent'    => (string)$request->headers->get('User-Agent', ''),
                    ],
                    'timeout'       => 3,
                    'verify_peer'   => false,
                    'verify_host'   => false,
                ])
                ->getStatusCode();

        } catch(\Throwable) {}
    }


    public function removeAllCookies() : static
    {
        $txtCookies = $_SERVER['HTTP_COOKIE'] ?? null;
        if( empty($txtCookies) ) {
            return $this;
        }

        $thePast = time() - 1000;

        $arrCookies = explode(';', $txtCookies);
        foreach($arrCookies as $cookie) {

            $parts  = explode('=', $cookie);
            $name   = trim($parts[0]);

            setcookie($name, '', ['expires' => $thePast]);
            setcookie($name, '', ['expires' => $thePast, 'path' => '/']);
        }

        return $this;
    }
}
