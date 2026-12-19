<?php
namespace App\Trait;

use Exception;
use TurboLabIt\Encryptor\Encryptor;


trait phpBBCookiesAuthenticatorTrait
{
    const string COOKIE_BASENAME_PHPBB                          = 'turbocookie_2021_';
    const string COOKIE_NO_REMEMBER_ME_WORKAROUND               = 'tli-login-no-remember-me-workaround';
    const string NO_REMEMBER_ME_WORKAROUND_KEY_FILENAME         = 'no-remember-me-cookie-secret';

    // shared by setting and deleting: a deletion must name the path and the domain the cookie has, or the browser keeps it
    const array NO_REMEMBER_ME_COOKIE_OPTIONS = [
        'path'      => '/',
        'domain'    => '',      // "this domain only, no subdomains"
        'secure'    => true,
        'httponly'  => true,
        'samesite'  => 'Strict'
    ];

    // these routes don't need the User object
    const array AUTH_IGNORED_ROUTES = [
        // binary image serving (nginx serves cache hits; PHP only builds misses)
        'app_image', 'app_image_shorturl', 'app_image_legacy_no-folder-mod',
        // RSS feeds (XML, no user)
        'app_feed', 'app_feed_fullfeed', 'app_feed_new_unpublished', 'app_sitemap_news',
        // canonical/legacy redirects (301/302, no rendering)
        'app_home_page_0-1', 'app_news_page_0-1', 'app_author_page_0-1', 'app_tag_page_0-1',
        'app_views_multi_page_0-1', 'app_article_shorturl', 'app_article_comments_legacy',
        'app_tag_legacy', 'app_newsletter', 'app_newsletter_opener',
        // user-free machine endpoints (shared-cached output)
        'app_manifest', 'app_calendar_events', 'app_calendar_videos', 'app_indexnow_key',
    ];

    protected Encryptor $encryptor;


    //<editor-fold defaultstate="collapsed" desc="*** 🚀 Main methods ***">
    public function setNoRememberMeCookie(array $arrData) : static
    {
        $cookieSecret =
            $this
                ->primeNoRememberMeEncryptor()
                ->encryptNoRememberMeCookieData($arrData);

        // expires at the end of the session
        setcookie( static::COOKIE_NO_REMEMBER_ME_WORKAROUND, $cookieSecret, ['expires' => 0] + static::NO_REMEMBER_ME_COOKIE_OPTIONS );

        return $this;
    }


    public function getNoRememberMeCookie() : ?array
    {
        $arrCookieValue =
            $this
                ->primeNoRememberMeEncryptor()
                ->decryptNoRememberMeCookieData();

        foreach(["id", "session_id", "timestamp"] as $requiredKey) {

            if( empty($arrCookieValue[$requiredKey]) ) {
                return null;
            }
        }

        return $arrCookieValue;
    }


    public function removeNoRememberMeCookie() : static
    {
        if( empty($_COOKIE[static::COOKIE_NO_REMEMBER_ME_WORKAROUND]) ) {
           return $this;
        }

        unset($_COOKIE[static::COOKIE_NO_REMEMBER_ME_WORKAROUND]);
        setcookie( static::COOKIE_NO_REMEMBER_ME_WORKAROUND, '', ['expires' => time()-3600] + static::NO_REMEMBER_ME_COOKIE_OPTIONS );
        return $this;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 👷 Internal methods ***">
    protected function primeNoRememberMeEncryptor() : static
    {
        // CSPRNG key auto-provisioned at var/encryptor/<filename>.key (0600), generated once then read back.
        // The var path is derived from THIS file's location (dirname(__DIR__, 2)), so it never depends on the CWD.
        $encryptionKey = Encryptor::getSuperSecureKey(
            dirname(__DIR__, 2) . '/var',
            static::NO_REMEMBER_ME_WORKAROUND_KEY_FILENAME
        );

        $this->encryptor = new Encryptor($encryptionKey);

        return $this;
    }


    protected function encryptNoRememberMeCookieData(array $data) : string { return $this->encryptor->encrypt($data); }


    protected function decryptNoRememberMeCookieData() : ?array
    {
        try {
            return $this->encryptor->decrypt($_COOKIE[static::COOKIE_NO_REMEMBER_ME_WORKAROUND] ?? null);
        } catch(Exception) { return null; }
    }
    //</editor-fold>
}
