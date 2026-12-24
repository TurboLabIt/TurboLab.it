<?php
namespace App\Tests\ZZ_Commands;

use App\Command\LogoManagerCommand;
use App\Service\Cms\Image;
use App\Tests\BaseT;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * LogoManager links images/logo/turbolab.it.png, the logo's address on the site, the forum, the e-mails and the feeds,
 * to the logo of the season: the Christmas one from 1 December to 9 January, the spring one from 20 March to 31 May, the
 * summer one from 1 June to 31 August, the Halloween one from 24 October to 2 November, the usual one in between (Zane,
 * 2026-12-11, 2026-12-23 and 2026-12-24). Cron runs it on the days the season changes, and every build runs it too.
 *
 * Each test works on a webroot of its own: the real link is never touched, since the smoke tests of the other ParaTest
 * workers read the file it points to (BaseT::internalImagesChecker()). Only the dry run uses the project's public/
 */
class LogoManagerTest extends BaseT
{
    use ClockSensitiveTrait;

    protected string $webrootDir;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        $this->webrootDir =
            sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('tli-logo-manager-test-') . DIRECTORY_SEPARATOR;

        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->webrootDir . LogoManagerCommand::LOGO_DEFAULT, 'the usual logo');
        $filesystem->dumpFile($this->webrootDir . LogoManagerCommand::LOGO_CHRISTMAS, 'the Christmas logo');
        $filesystem->dumpFile($this->webrootDir . LogoManagerCommand::LOGO_SPRING, 'the spring logo');
        $filesystem->dumpFile($this->webrootDir . LogoManagerCommand::LOGO_SUMMER, 'the summer logo');
        $filesystem->dumpFile($this->webrootDir . LogoManagerCommand::LOGO_HALLOWEEN, 'the Halloween logo');
    }


    #[\Override]
    protected function tearDown() : void
    {
        new Filesystem()->remove($this->webrootDir);
        parent::tearDown();
    }


    public static function provideDaysOfTheYear() : array
    {
        $default    = LogoManagerCommand::LOGO_DEFAULT;
        $christmas  = LogoManagerCommand::LOGO_CHRISTMAS;
        $spring     = LogoManagerCommand::LOGO_SPRING;
        $summer     = LogoManagerCommand::LOGO_SUMMER;
        $halloween  = LogoManagerCommand::LOGO_HALLOWEEN;

        return [
            'the last moment of Christmas'      => ['2026-01-09 23:59:59', $christmas],
            'the first moment after Christmas'  => ['2026-01-10 00:00:00', $default],
            'a leap day'                        => ['2028-02-29 12:00:00', $default],
            'the last moment before spring'     => ['2027-03-19 23:59:59', $default],
            'the first moment of spring'        => ['2027-03-20 00:00:00', $spring],
            'April'                             => ['2027-04-15 12:00:00', $spring],
            'the last moment of spring'         => ['2027-05-31 23:59:59', $spring],
            'the first moment of summer'        => ['2027-06-01 00:00:00', $summer],
            'July'                              => ['2027-07-15 12:00:00', $summer],
            'the last moment of summer'         => ['2027-08-31 23:59:59', $summer],
            'the first moment after summer'     => ['2027-09-01 00:00:00', $default],
            'October'                           => ['2027-10-15 12:00:00', $default],
            'the last moment before Halloween'  => ['2027-10-23 23:59:59', $default],
            'the first moment of Halloween'     => ['2027-10-24 00:00:00', $halloween],
            'Halloween night'                   => ['2027-10-31 23:59:59', $halloween],
            'the last moment of Halloween'      => ['2027-11-02 23:59:59', $halloween],
            'the first moment after Halloween'  => ['2027-11-03 00:00:00', $default],
            'the last moment before Christmas'  => ['2026-11-30 23:59:59', $default],
            'the first moment of Christmas'     => ['2026-12-01 00:00:00', $christmas],
            'Christmas Day'                     => ['2026-12-25 12:00:00', $christmas],
            'New Year\'s Eve'                   => ['2026-12-31 23:59:59', $christmas],
            'New Year\'s Day'                   => ['2027-01-01 00:00:00', $christmas],
        ];
    }


    #[DataProvider('provideDaysOfTheYear')]
    public function testTheLogoFollowsTheSeason(string $runAt, string $expectedLogo) : void
    {
        static::mockTime( new DateTimeImmutable($runAt) );
        $this->runLogoManager();
        $this->assertLinkedTo($expectedLogo);
    }


    public function testEachSeasonChangeReplacesTheLink() : void
    {
        static::mockTime( new DateTimeImmutable('2026-11-30 23:59:59') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_DEFAULT);

        // the cron's runs
        static::mockTime( new DateTimeImmutable('2026-12-01 00:00:00') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_CHRISTMAS);

        static::mockTime( new DateTimeImmutable('2027-01-10 00:00:00') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_DEFAULT);

        static::mockTime( new DateTimeImmutable('2027-03-20 00:00:00') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_SPRING);

        static::mockTime( new DateTimeImmutable('2027-06-01 00:00:00') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_SUMMER);

        static::mockTime( new DateTimeImmutable('2027-09-01 00:00:00') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_DEFAULT);

        static::mockTime( new DateTimeImmutable('2027-10-24 00:00:00') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_HALLOWEEN);

        static::mockTime( new DateTimeImmutable('2027-11-03 00:00:00') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_DEFAULT);

        // a build later that day
        $output = $this->runLogoManager();
        $this->assertStringContainsString('Already linked: nothing to do', $output);
        $this->assertLinkedTo(LogoManagerCommand::LOGO_DEFAULT);
    }


    public function testAFileInPlaceOfTheLinkIsReplaced() : void
    {
        file_put_contents($this->webrootDir . LogoManagerCommand::LINK_PATH, 'a copy of a logo');

        static::mockTime( new DateTimeImmutable('2026-12-01 00:00:00') );
        $this->runLogoManager();
        $this->assertLinkedTo(LogoManagerCommand::LOGO_CHRISTMAS);
    }


    /**
     * Linked all the same, as Zane asked (2026-12-11: the Christmas logo didn't exist yet): the run says so, and succeeds
     */
    public function testAMissingLogoIsLinkedAnyway() : void
    {
        new Filesystem()->remove($this->webrootDir . LogoManagerCommand::LOGO_CHRISTMAS);

        static::mockTime( new DateTimeImmutable('2026-12-01 00:00:00') );
        $output = $this->runLogoManager();

        $this->assertLinkedTo(LogoManagerCommand::LOGO_CHRISTMAS);
        $this->assertStringContainsString("doesn't exist", $output, "The run must say that the logo it linked is missing");
    }


    public function testADryRunLinksNothing() : void
    {
        static::mockTime( new DateTimeImmutable('2026-11-30 12:00:00') );
        $this->runLogoManager();

        static::mockTime( new DateTimeImmutable('2026-12-01 12:00:00') );
        $output = $this->runLogoManager(['--dry-run' => true]);

        $this->assertLinkedTo(LogoManagerCommand::LOGO_DEFAULT);
        $this->assertStringContainsString('Skipped: a dry run links nothing', $output);
        $this->assertStringContainsString($this->webrootDir . LogoManagerCommand::LOGO_CHRISTMAS, $output,
            "A dry run must say which logo a real run would link");
    }


    /**
     * The command as the container builds it, so as cron and the build run it: on the project's public/ folder. A dry
     * run, which leaves the real link as it is
     */
    public function testTheCronAndTheBuildWorkOnTheProjectWebroot() : void
    {
        $output = new BufferedOutput();
        $result = static::getService(LogoManagerCommand::class)->run(new ArrayInput(['--dry-run' => true]), $output);
        $text   = $output->fetch();

        $this->assertSame(LogoManagerCommand::SUCCESS, $result, $text);

        $webrootDir = static::getService(ProjectDir::class)->getProjectDir('public');
        $this->assertStringContainsString($webrootDir . LogoManagerCommand::LINK_PATH, $text);

        // LOGO_SUMMER isn't here because its image doesn't exist yet: add it with its file
        foreach([
            LogoManagerCommand::LOGO_DEFAULT, LogoManagerCommand::LOGO_CHRISTMAS, LogoManagerCommand::LOGO_SPRING,
            LogoManagerCommand::LOGO_HALLOWEEN
        ] as $logo) {
            $this->assertFileExists($webrootDir . $logo, "Every season's logo must exist: the site links it by itself");
        }
    }


    /**
     * Never the link: the copies keep their watermark until a deploy empties their cache, so a Christmas watermark would
     * outlive the season, and a Christmas logo still missing would break every watermarked copy
     */
    public function testTheWatermarkIsNotTheLogoOfTheSeason() : void
    {
        $watermarkPath = static::getService(ProjectDir::class)->getProjectDir('public') . Image::WATERMARK_FILEPATH;

        $this->assertFileExists($watermarkPath);
        $this->assertFalse(is_link($watermarkPath), "The watermark must be a logo's own file, not a link");
    }


    protected function runLogoManager(array $arrOptions = []) : string
    {
        $output = new BufferedOutput();
        $result = new LogoManagerCommand($this->webrootDir)->run(new ArrayInput($arrOptions), $output);
        $text   = $output->fetch();

        $this->assertSame(LogoManagerCommand::SUCCESS, $result, $text);
        return $text;
    }


    protected function assertLinkedTo(string $expectedLogo) : void
    {
        $linkPath = $this->webrootDir . LogoManagerCommand::LINK_PATH;

        $this->assertTrue(is_link($linkPath), "##$linkPath## must be a link");
        $this->assertSame($this->webrootDir . $expectedLogo, readlink($linkPath));

        // the link made aside was renamed into place, not left behind
        $this->assertSame(
            ['2013', basename(LogoManagerCommand::LINK_PATH)],
            array_values( array_diff(scandir( dirname($linkPath) ), ['.', '..']) )
        );
    }
}
