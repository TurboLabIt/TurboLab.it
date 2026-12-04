<?php
namespace App\Tests\Smoke;

use App\Service\Cms\Article;
use App\Service\User;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\Depends;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;


class NewsletterTest extends BaseT
{
    public function testAppNewsletterIndex() : void
    {
        $articleUrl = static::getArticle(Article::ID_NEWSLETTER)->getUrl();
        $this->expectRedirect('/newsletter', $articleUrl, Response::HTTP_FOUND);
    }


    protected function getPreviewUrl() : string
        { return $this->generateUrl() . 'newsletter/anteprima'; }


    public function testPreview() : void
    {
        $url  = $this->getPreviewUrl();
        $html = $this->fetchHtml($url);
        $this->assertStringContainsStringIgnoringCase('Ciao System', $html);
        $this->assertStringContainsStringIgnoringCase('Non vuoi più ricevere queste email', $html);
        $this->assertStringContainsStringIgnoringCase('abbiamo inviato questa email a', $html);
        $this->assertStringContainsStringIgnoringCase('info.system@turbolab.it', $html);
        $this->assertStringContainsStringIgnoringCase('Articoli e news', $html);
        $this->assertStringContainsStringIgnoringCase('Dal forum', $html);

        $this->assertSelectorCount(5, 'body h2');
    }


    public function testPreviewLinks() : void
    {
        $url = $this->getPreviewUrl();
        $crawler = $this->fetchDomNode($url, 'body');
        $this->internalLinksChecker($crawler);
    }


    public function testPreviewImages() : void
    {
        $url = $this->getPreviewUrl();
        $crawler = $this->fetchDomNode($url, 'body');
        $this->internalImagesChecker($crawler);
    }


    public function testUnsubscribe() : string
    {
        $firstUnsubscribeUrl = null;

        $url = $this->getPreviewUrl();
        $links = $this->fetchDomNode($url, 'body')->filter('a');
        foreach($links->extract(['href']) as $href) {

            if( stripos($href, 'newsletter/disiscrizione') === false ) {
                continue;
            }

            if( empty($firstUnsubscribeUrl) ) {

                $firstUnsubscribeUrl = $href;

            } else {

                $this->assertSame($firstUnsubscribeUrl, $href);
            }

            $this->fetchDomNode($href);
        }

        $this->assertNotEmpty($firstUnsubscribeUrl);

        return $firstUnsubscribeUrl;
    }


    #[Depends('testUnsubscribe')]
    public function testResubscribe(string $unsubscribeUrl) : void
    {
        // a button that posts, not a link: crawlers went back and forth between the two pages through their links
        $page = $this->fetchDomNode($unsubscribeUrl, 'body');
        $this->assertCount(0, $page->filter('a[href*="newsletter/iscrizione"]'));

        $subscribeUrl = $page->filter('form[method="post"][action*="newsletter/iscrizione"]')->attr('action');
        $this->assertNotEmpty($subscribeUrl);
        $this->fetchHtml($subscribeUrl, Request::METHOD_POST);
    }


    public function testUnsubscribeAlreadyUnsubscribedError() : void
    {
        $user = static::getUser();
        $user->unsubscribeFromNewsletter();
        $this->getEntityManager()->flush();

        $unsubscribeUrl = $user->getNewsletterUnsubscribeUrl();
        $this->browse($unsubscribeUrl);
        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $subscribeUrl = $user->getNewsletterSubscribeUrl();
        $this->fetchHtml($subscribeUrl, Request::METHOD_POST);

        // system must not receive the newsletter
        $user->unsubscribeFromNewsletter();
        $this->getEntityManager()->flush();
    }


    public function testSubscribeAlreadySubscribedError() : void
    {
        $user = static::getUser();
        $user->subscribeToNewsletter();
        $this->getEntityManager()->flush();

        $subscribeUrl = $user->getNewsletterSubscribeUrl();
        $this->browse($subscribeUrl, Request::METHOD_POST);
        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $unsubscribeUrl = $user->getNewsletterUnsubscribeUrl();
        $this->fetchHtml($unsubscribeUrl);

        // system must not receive the newsletter
        $user->unsubscribeFromNewsletter();
        $this->getEntityManager()->flush();
    }


    public function testSubscribeRefusesGet() : void
    {
        // a crawler with links to the subscribe page still queued changes nothing
        $user = static::getUser();
        $user->unsubscribeFromNewsletter();
        $this->getEntityManager()->flush();

        $this->browse( $user->getNewsletterSubscribeUrl() );
        $this->assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->assertFalse( $this->isTesterSubscribed() );
    }


    public function testResultPagesOfferButtonsNotLinks() : void
    {
        $user = static::getUser();
        $user->subscribeToNewsletter();
        $this->getEntityManager()->flush();

        // unsubscribed through the e-mail's link, which stays a plain link: the way back is a button
        $page = $this->fetchDomNode($user->getNewsletterUnsubscribeUrl());
        $this->assertFalse( $this->isTesterSubscribed() );
        $this->assertSame('noindex,nofollow', $page->filter('meta[name="robots"]')->attr('content'));
        $this->assertCount(0, $page->filter('a[href*="newsletter/iscrizione"]'));
        $subscribeUrl = $page->filter('form[method="post"][action*="newsletter/iscrizione"]')->attr('action');

        // subscribed again through that button: the way back is a button too
        $page = $this->browse($subscribeUrl, Request::METHOD_POST);
        $this->assertResponseIsSuccessful();
        $this->assertTrue( $this->isTesterSubscribed() );
        $this->assertSame('noindex,nofollow', $page->filter('meta[name="robots"]')->attr('content'));
        $this->assertCount(0, $page->filter('a[href*="newsletter/disiscrizione"]'));
        $unsubscribeUrl = $page->filter('form[method="post"][action*="newsletter/disiscrizione"]')->attr('action');

        $this->browse($unsubscribeUrl, Request::METHOD_POST);
        $this->assertResponseIsSuccessful();
        $this->assertFalse( $this->isTesterSubscribed() );
    }


    public function testPreviewIsNoindex() : void
    {
        // it carries the unsubscribe link of its reader, System's for whoever isn't logged in
        $this->browse( $this->getPreviewUrl() );
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
    }


    // from the database: the entity manager of the requests isn't this one
    private function isTesterSubscribed() : bool
    {
        return (bool)static::getEntityManager()->getConnection()->fetchOne(
            "SELECT user_allow_massemail FROM " . $_ENV["APP_FORUM_DB_NAME"] . ".phpbb_users WHERE user_id = ?",
            [User::ID_TESTER]
        );
    }
}
