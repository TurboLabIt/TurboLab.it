<?php
namespace App\Tests\Smoke;

use App\Service\GitCommit;
use App\Service\ServerInfo;
use App\Tests\BaseT;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Process\Process;


/**
 * The three tables of /info (Applicazione, Stack tecnologico, Hardware), rendered from the template the page
 * includes for logged-in users only (StaffNoAdsTest opens the whole page logged in), and the commit the first one
 * shows, read from what scripts/server-info-dump.sh writes
 */
class ServerInfoTest extends BaseT
{
    private const string HASH                   = 'fcd33280ae480ceb557247b501ad90c7082ea153';
    private const string TAPATALK_REMOVED_URL   = 'https://turbolab.it/forum/viewtopic.php?p=106516#p106516';


    public static function commitDumpProvider() : array
    {
        return [
            'a commit made in Italy' => [
                self::HASH . "\nfcd33280\n2026-11-30T12:28:52+01:00\ntests: the subject\n",
                '2026-11-30T12:28:52+01:00', 'tests: the subject'
            ],
            'a commit made in UTC, which git dates with a Z' => [
                self::HASH . "\nfcd33280\n2026-11-30T11:28:52Z\ntests: the subject\n",
                '2026-11-30T11:28:52+00:00', 'tests: the subject'
            ],
            'a commit without a subject' => [
                self::HASH . "\nfcd33280\n2026-11-30T12:28:52+01:00\n\n",
                '2026-11-30T12:28:52+01:00', ''
            ],
        ];
    }


    #[DataProvider('commitDumpProvider')]
    public function testTheCommitIsReadFromTheDump(string $dump, string $expectedDate, string $expectedMessage) : void
    {
        $commit = GitCommit::fromDump($dump);

        $this->assertNotNull($commit);
        $this->assertSame(self::HASH, $commit->hash);
        $this->assertSame('fcd33280', $commit->shortHash);
        $this->assertSame($expectedDate, $commit->date->format(DATE_ATOM));
        $this->assertSame($expectedMessage, $commit->message);
        $this->assertSame('https://github.com/TurboLabIt/TurboLab.it/commit/' . self::HASH, $commit->getUrl());
    }


    public static function noCommitProvider() : array
    {
        return [
            'the format before 2026-11-30, the short hash only' => ["fcd33280\n"],
            'an empty file' => [''],
            "an error of git's" => [
                "fatal: detected dubious ownership in repository at '/var/www/turbolab.it'\n" .
                "To add an exception for this directory, call:\n\n\tgit config --global --add safe.directory /var/www/turbolab.it\n"
            ],
            "a short hash that is not the hash's" => [self::HASH . "\nabcdef12\n2026-11-30T12:28:52+01:00\nsubject\n"],
            'a date that is no date' => [self::HASH . "\nfcd33280\nieri\nsubject\n"],
        ];
    }


    #[DataProvider('noCommitProvider')]
    public function testWhatIsNoCommitGivesNone(string $dump) : void
    {
        $this->assertNull( GitCommit::fromDump($dump) );
    }


    public function testTheDumpScriptWritesWhatTheParserReads() : void
    {
        $script = (string)file_get_contents( static::getProjectFilePath('scripts/server-info-dump.sh') );
        $this->assertSame(1, preg_match("/git log -1 --format='([^']+)'/", $script, $arrMatches),
            "server-info-dump.sh doesn't dump the commit with git log --format any more: GitCommit::fromDump() must change with it");

        $projectDir = static::getProjectFilePath('');
        $dump = new Process(['git', 'log', '-1', '--format=' . $arrMatches[1]], $projectDir)->mustRun()->getOutput();
        $head = new Process(['git', 'rev-parse', 'HEAD'], $projectDir)->mustRun()->getOutput();

        $commit = GitCommit::fromDump($dump);
        $this->assertNotNull($commit, "GitCommit::fromDump() can't read what server-info-dump.sh writes: ##$dump##");
        $this->assertSame(trim($head), $commit->hash);
    }


    public function testALongMessageIsCutBeforeAWord() : void
    {
        $longMessage = trim( str_repeat('parola ', 100) );
        $excerpt = $this->buildCommit($longMessage)->getMessageExcerpt();

        $this->assertLessThanOrEqual(GitCommit::MESSAGE_EXCERPT_LENGTH, mb_strlen($excerpt));
        $this->assertStringEndsWith(' parola…', $excerpt);
        $this->assertStringStartsWith(mb_substr($excerpt, 0, -1), $longMessage);

        $this->assertSame('tests: a short subject', $this->buildCommit('tests: a short subject')->getMessageExcerpt());
    }


    public function testTheThreeTables() : void
    {
        $serverInfo = $this->getServerInfo();
        $arrAppInfo = $serverInfo->getAppInfo();
        $arrAppInfo['gitCommit']        = $this->buildCommit('tests: the subject');
        $arrAppInfo['tapatalkVersion']  = '';

        $crawler = $this->render($arrAppInfo, $serverInfo->getServerInfo());

        $this->assertSame(
            ['Applicazione', 'Stack tecnologico', 'Hardware'], $crawler->filter('h3')->each(fn(Crawler $h3) => $h3->text())
        );

        $arrLabels =
            $crawler->filter('table')->each(
                fn(Crawler $table) => $table->filter('tr')->each( fn(Crawler $row) => $row->filter('td')->first()->text() )
            );

        $this->assertSame([
            ['Ambiente', 'Versione sito (git commit)', 'Versione Symfony', 'Versione phpBB', 'Versione Tapatalk'],
            ['Sistema operativo', 'Kernel', 'Uptime', 'Server web', 'Versione PHP', 'Versione MySQL'],
            ['CPU', 'Numero core CPU', 'Carico CPU', 'RAM installata', 'RAM libera', 'Swap', 'Capacità disco', 'Spazio su disco disp.']
        ], $arrLabels);

        $this->assertSame('test', $this->getValue($crawler, 0)->text());

        // in the site's time zone, Rome's
        $commitCell = $this->getValue($crawler, 1);
        $this->assertSame('30/11/2026 12:28 · fcd33280 tests: the subject', $commitCell->text());
        $this->assertSame('fcd33280', $commitCell->filter('a')->text());
        $this->assertSame('https://github.com/TurboLabIt/TurboLab.it/commit/' . self::HASH, $commitCell->filter('a')->attr('href'));

        // the release page of the minor version that runs: 8.2.0 ➡ /releases/8.2
        $symfonyLink = $this->getValue($crawler, 2)->filter('a');
        $this->assertSame(Kernel::VERSION, $symfonyLink->text());
        $this->assertSame(
            'https://symfony.com/releases/' . implode('.', array_slice(explode('.', Kernel::VERSION), 0, 2)),
            $symfonyLink->attr('href')
        );

        $this->assertSame($serverInfo->getPhpBBVersion(), $this->getValue($crawler, 3)->text());

        $tapatalkLink = $this->getValue($crawler, 4)->filter('a');
        $this->assertSame('Rimosso', $tapatalkLink->text());
        $this->assertSame(self::TAPATALK_REMOVED_URL, $tapatalkLink->attr('href'));
    }


    public function testWithoutADumpOrWithTapatalkBack() : void
    {
        $serverInfo = $this->getServerInfo();
        $arrAppInfo = $serverInfo->getAppInfo();
        $arrAppInfo['gitCommit']        = null;
        $arrAppInfo['tapatalkVersion']  = '2.1.6';

        $crawler = $this->render($arrAppInfo, $serverInfo->getServerInfo());

        $this->assertSame('--', $this->getValue($crawler, 1)->text());
        $this->assertCount(0, $this->getValue($crawler, 1)->filter('a'));
        $this->assertSame('2.1.6', $this->getValue($crawler, 4)->text());
        $this->assertCount(0, $this->getValue($crawler, 4)->filter('a'));
    }


    private function getServerInfo() : ServerInfo { return static::getService(ServerInfo::class); }


    private function buildCommit(string $message) : GitCommit
    {
        return new GitCommit(self::HASH, 'fcd33280', new DateTimeImmutable('2026-11-30T12:28:52+01:00'), $message);
    }


    private function render(array $arrAppInfo, array $arrServerInfo) : Crawler
    {
        $html =
            static::getTwig()->render('info/server-info.html.twig', [
                'AppInfo'       => $arrAppInfo,
                'ServerInfo'    => $arrServerInfo
            ]);

        return new Crawler($html);
    }


    /** the value of a row of the Applicazione table */
    private function getValue(Crawler $crawler, int $row) : Crawler
    {
        return $crawler->filter('table')->first()->filter('tr')->eq($row)->filter('td')->eq(1);
    }
}
