<?php
namespace App\Tests\ZZ_Commands;

use App\Command\NewsletterSendCommand;
use App\Entity\Cms\Article as ArticleEntity;
use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Tests\BaseT;
use Doctrine\DBAL\Connection;
use Meilisearch\Bundle\SearchManagerInterface;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email;
use TurboLabIt\BaseCommand\Service\Options;


/**
 * The weekly newsletter as the cron sends it: who gets it, what is in each e-mail, whether its unsubscribe link works.
 *
 * Nothing leaves the box: every transport of these kernels is Symfony's null one, which keeps the e-mails for the test.
 * The members and the articles are made here, in a transaction rolled back after each test: no other process sees them.
 *
 * The command runs in this class only: while it runs it locks itself, and another class would find it busy
 */
class NewsletterSendTest extends BaseT
{
    private const string FIXTURE_PREFIX     = 'tli-test-newsletter-send-';
    private const array MAILER_ENV_NAMES    = ['MAILER_DSN', 'MAILER_DSN_NEWSLETTER'];

    // the two test accounts among the command's test recipients: UserCollection::loadNewsletterTestRecipients()
    private const array TEST_RECIPIENT_IDS  = [7238, 7239];

    private array $arrOriginalEnv = [];


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        foreach(self::MAILER_ENV_NAMES as $name) {
            foreach(['_ENV' => $_ENV, '_SERVER' => $_SERVER] as $source => $arrValues) {
                $this->arrOriginalEnv[$source][$name] = $arrValues[$name] ?? null;
            }

            $_ENV[$name] = $_SERVER[$name] = 'null://null';
        }

        // a kernel booted before this has the box's own transports
        static::ensureKernelShutdown();
        static::$client = null;
        $this->getConnection()->beginTransaction();
    }


    public function testEachRecipientGetsAnEmailOfTheirOwn() : void
    {
        $this->subscribeTheTestRecipients();
        $arrEmails = $this->sendToTheTestRecipients();

        // the System user, the two test accounts and the two services that rate a message
        $this->assertCount(5, $arrEmails);

        foreach($arrEmails as $address => $email) {

            $this->assertSame([], [...$email->getCc(), ...$email->getBcc()], "A newsletter to $address is also for somebody else");

            // the link of the header in the text, twice, and no other
            $url = $this->getUnsubscribeUrl($email);
            $arrLinks = new Crawler((string)$email->getHtmlBody())->filter('a[href*="/newsletter/disiscrizione/"]')->extract(['href']);
            $this->assertSame([$url, $url], $arrLinks, "The links in the e-mail to $address");
        }
    }


    public function testWithoutTheOptionNothingIsSent() : void
    {
        $this->runNewsletterSend([]);
        $this->assertCount(0, static::getMailerMessages());
    }


    public function testTheUnsubscribeButtonOfTheMailProgramUnsubscribesItsReaderOnly() : void
    {
        $this->subscribeTheTestRecipients();
        [$readerId, $otherId] = self::TEST_RECIPIENT_IDS;

        $email = $this->sendToTheTestRecipients()[ static::getUser($readerId)->getEmail() ];

        // RFC 8058: the mail program posts this to the address in the header, without opening the page
        $this->assertSame('List-Unsubscribe=One-Click', $email->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString());

        // the client's first request is still in this kernel, hence in the transaction
        static::$client->request(Request::METHOD_POST, $this->getUnsubscribeUrl($email), ['List-Unsubscribe' => 'One-Click']);
        $this->assertResponseIsSuccessful();

        $this->assertFalse( $this->isSubscribed($readerId), "The reader is still subscribed" );
        $this->assertTrue( $this->isSubscribed($otherId), "Somebody else was unsubscribed" );
    }


    public function testItCarriesTheArticlesOutInTheWeekAndNoOther() : void
    {
        $arrTitles = [
            'out'       => $this->insertArticle(PublishingStatus::PUBLISHED, '-1 DAY'),
            'draft'     => $this->insertArticle(PublishingStatus::DRAFT, '-1 DAY'),
            'in review' => $this->insertArticle(PublishingStatus::READY_FOR_REVIEW, '-1 DAY'),
            'blocked'   => $this->insertArticle(PublishingStatus::KO, '-1 DAY'),
            'upcoming'  => $this->insertArticle(PublishingStatus::PUBLISHED, '+1 DAY'),
            'old'       => $this->insertArticle(PublishingStatus::PUBLISHED, '-8 DAY')
        ];

        $email  = array_first( $this->sendToTheTestRecipients() );
        $html   = (string)$email->getHtmlBody();

        $arrFound = array_keys( array_filter($arrTitles, fn(string $title) => str_contains($html, $title)) );
        $this->assertSame(['out'], $arrFound);

        // who reads the e-mail as plain text gets it too
        $this->assertStringContainsString($arrTitles['out'], (string)$email->getTextBody());
    }


    public function testTheRealRecipientsAreTheActiveMembersWhoSubscribed() : void
    {
        // phpBB's user_type: 0 is a member, 1 one who never activated the account (or was deactivated)
        $subscribed     = $this->insertMember(0, true);
        $unsubscribed   = $this->insertMember(0, false);
        $inactive       = $this->insertMember(1, true);

        // the list of who would get it: a dry run sends nothing
        $output = $this->runNewsletterSend(['--' . NewsletterSendCommand::CLI_OPT_REAL_RECIPIENTS => true, '--' . Options::CLI_OPT_DRY_RUN => true]);

        // a failure must print the test's own addresses only
        $arrListed = array_filter([$subscribed, $unsubscribed, $inactive], fn(string $address) => str_contains($output, "<$address>"));
        $this->assertSame([$subscribed], $arrListed, "Of a subscriber, one who unsubscribed and an inactive account");
        $this->assertCount(0, static::getMailerMessages());
    }


    public function testOffProductionItRefusesToWriteToTheRealRecipients() : void
    {
        $refusal = null;
        try {
            $this->runNewsletterSend(['--' . NewsletterSendCommand::CLI_OPT_REAL_RECIPIENTS => true, '--' . Options::CLI_OPT_SEND_MESSAGES => true]);
        } catch(RuntimeException $ex) {
            $refusal = $ex->getMessage();
        }

        $this->assertStringContainsString('Cannot use real recipients', (string)$refusal,
            "Off production the command must write to nobody real");

        $this->assertCount(0, static::getMailerMessages());
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = $this->getConnection();

        if( $connection->isTransactionActive() ) {

            // the web copy went to the search index too, which isn't in the transaction
            $webCopy = static::getEntityManager()->getRepository(ArticleEntity::class)->findExistingNewsletterOnTheWeb();
            $connection->rollBack();
            $this->restoreInTheSearchIndex($webCopy);
        }

        foreach($this->arrOriginalEnv as $source => $arrValues) {
            foreach($arrValues as $name => $value) {

                if( $source === '_ENV' ) {
                    $_ENV[$name] = $value;
                } else {
                    $_SERVER[$name] = $value;
                }
            }
        }

        parent::tearDown();

        // the next class gets a kernel with the box's own transports
        static::$client = null;
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    private function subscribeTheTestRecipients() : void
    {
        foreach(self::TEST_RECIPIENT_IDS as $userId) {
            $this->getConnection()->update($this->getUsersTable(), ['user_allow_massemail' => 1], ['user_id' => $userId]);
            $this->assertTrue( $this->isSubscribed($userId), "The forum has no user $userId" );
        }
    }


    /** the address of the new member */
    private function insertMember(int $userType, bool $isSubscribed) : string
    {
        $username = uniqid(self::FIXTURE_PREFIX);

        $this->getConnection()->insert($this->getUsersTable(), [
            'username'              => $username,
            'username_clean'        => $username,
            'user_email'            => "$username@example.com",
            'user_type'             => $userType,
            'user_allow_massemail'  => (int)$isSubscribed,
            'user_permissions'      => '',
            'user_sig'              => ''
        ]);

        return "$username@example.com";
    }


    /** the title of the new article. In SQL: a save through the services would send it to the search index too */
    private function insertArticle(PublishingStatus $status, string $publishedAt) : string
    {
        $title = uniqid(self::FIXTURE_PREFIX, true);

        $this->getConnection()->executeStatement("
            INSERT INTO article (title, abstract, format, publishing_status, published_at, created_at, updated_at)
            VALUES (?, 'Articolo di prova', ?, ?, NOW() + INTERVAL $publishedAt, NOW(), NOW())
        ", [$title, ArticleFormat::ARTICLE->value, $status->value]);

        return $title;
    }


    private function restoreInTheSearchIndex(?ArticleEntity $webCopy) : void
    {
        if( $webCopy === null ) {
            return;
        }

        static::unindexArticles([$webCopy]);

        $entityManager = static::getEntityManager();
        $entityManager->clear();

        $committed = $entityManager->find(ArticleEntity::class, $webCopy->getId());
        if( $committed !== null ) {
            static::getService(SearchManagerInterface::class)->index($committed);
        }
    }


    private function isSubscribed(int $userId) : bool
    {
        return (bool)$this->getConnection()
            ->fetchOne("SELECT user_allow_massemail FROM " . $this->getUsersTable() . " WHERE user_id = ?", [$userId]);
    }


    private function getUsersTable() : string { return $_ENV['APP_FORUM_DB_NAME'] . '.phpbb_users'; }

    private function getConnection() : Connection { return static::getEntityManager()->getConnection(); }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 📬 the command and its e-mails ***">
    private function runNewsletterSend(array $arrOptions) : string
    {
        $output     = new BufferedOutput();
        $exitCode   = static::getService(NewsletterSendCommand::class)->run(new ArrayInput($arrOptions), $output);
        $this->assertSame(NewsletterSendCommand::SUCCESS, $exitCode);
        return $output->fetch();
    }


    /** @return array<string, Email> by recipient */
    private function sendToTheTestRecipients() : array
    {
        $this->runNewsletterSend(['--' . Options::CLI_OPT_SEND_MESSAGES => true]);

        $arrEmails = [];
        foreach(static::getMailerMessages() as $email) {

            $this->assertInstanceOf(Email::class, $email);
            $this->assertCount(1, $email->getTo());
            $arrEmails[ $email->getTo()[0]->getAddress() ] = $email;
        }

        return $arrEmails;
    }


    private function getUnsubscribeUrl(Email $email) : string
    {
        $header = (string)$email->getHeaders()->get('List-Unsubscribe')?->getBodyAsString();
        $this->assertMatchesRegularExpression('#^<https://[^<>\s]+/newsletter/disiscrizione/[^<>\s]+>$#', $header);
        return trim($header, '<>');
    }
    //</editor-fold>
}
