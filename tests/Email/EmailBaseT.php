<?php
namespace App\Tests\Email;

use App\Service\Cms\Article;
use App\Service\User;
use App\Tests\BaseT;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;


abstract class EmailBaseT extends BaseT
{
    protected function expectArticleNotificationFrom(User $currentUser, TemplatedEmail $email) : static
    {
        $actualFrom = $email->getFrom();
        $this->assertCount(1, $actualFrom);
        $actualFrom = array_first($actualFrom);

        $this->assertEqualsIgnoringCase( $currentUser->getUsername(), $actualFrom->getName() );
        $this->assertEqualsIgnoringCase( $this->getUser(User::ID_DEFAULT_ADMIN)->getEmail(), $actualFrom->getAddress() );

        return $this;
    }


    protected function expectArticleNotificationTo(array $arrExpectedRecipients, User $currentUser, TemplatedEmail $email) : static
    {
        // User::ID_DEFAULT_ADMIN is both author and the user publishing the content --> he must not get the "to" email
        unset($arrExpectedRecipients[ $currentUser->getId() ]);

        $arrActualRecipients = $email->getTo();

        $this->assertSameSize($arrExpectedRecipients, $arrActualRecipients);
        $numOk = 0;

        foreach($arrExpectedRecipients as $user) {

            $this->assertInstanceOf(User::class, $user);

            $userName   = $user->getUsername();
            $userEmail  = $user->getEmail();

            foreach($arrActualRecipients as $recipient) {

                $actualName     = $recipient->getName();
                $actualEmail    = $recipient->getAddress();

                if( $userName == $actualName && $userEmail == $actualEmail) {

                    $numOk++;
                    break;
                }
            }
        }

        $this->assertSame( count($arrExpectedRecipients), $numOk );

        return $this;
    }


    protected function expectArticleNotificationCC(User $currentUser, TemplatedEmail $email) : static
    {
        $arrCC = $email->getCc();
        $this->assertCount(1, $arrCC);
        $ccAddress = array_first($arrCC);

        $this->assertEqualsIgnoringCase( $currentUser->getUsername(), $ccAddress->getName() );
        $this->assertEqualsIgnoringCase( $currentUser->getEmail(), $ccAddress->getAddress() );

        return $this;
    }


    protected function expectArticleNotificationSubject(Article $article, TemplatedEmail $email) : static
    {
        $this->assertNoEntities($email->getSubject());
        $articleTitleNoSpecialChars = html_entity_decode($article->getTitle(), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsStringIgnoringCase($articleTitleNoSpecialChars, $email->getSubject() );

        return $this;
    }


    protected function expectArticleNotificationPluralText(string $html) : static
    {
        $this->assertStringContainsStringIgnoringCase(' vi informo ', $html);
        $this->assertStringNotContainsStringIgnoringCase(' ti ', $html);

        return $this;
    }


    protected function expectArticleNotificationSingularText(string $html) : static
    {
        $this->assertStringContainsStringIgnoringCase(' ti informo ', $html);
        $this->assertStringNotContainsStringIgnoringCase(' vi ', $html);

        return $this;
    }


    protected function expectArticleNotificationReplyOnForumWarning(string $html) : static
    {
        $this->assertStringContainsStringIgnoringCase('non rispondere a questa email', $html);
        $this->assertStringContainsStringIgnoringCase('scrivi sul forum', $html);

        return $this;
    }
}
