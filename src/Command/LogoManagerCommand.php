<?php
namespace App\Command;

use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;

use function Symfony\Component\Clock\now;


/**
 * 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/brand.md
 */
#[AsCommand(
    name: 'LogoManager',
    description: 'Link the logo of the season: Christmas (1 December - 17 January), spring (20 March - 31 May), summer (1 June - 31 August), Halloween (24 October - 2 November) or the usual one'
)]
class LogoManagerCommand extends AbstractBaseCommand
{
    // the logo's address on the site, the forum, the e-mails and the feeds: a link to the logo of the season
    const string LINK_PATH          = 'images/logo/turbolab.it.png';
    const string LOGO_DEFAULT       = 'images/logo/2013/turbolab.it-2013-finale-tiny.png';
    const string LOGO_CHRISTMAS     = 'images/logo/2013/turbolab.it-2013-base-natale-animated-tiny.png';
    const string LOGO_SPRING        = 'images/logo/2013/turbolab.it-2013-base-primavera-animated-tiny.png';
    const string LOGO_SUMMER        = 'images/logo/2013/turbolab.it-2013-base-estate-animated-tiny.png';
    const string LOGO_HALLOWEEN     = 'images/logo/2013/turbolab.it-2013-base-halloween-animated-tiny.png';

    // the first and the last day of each season, as month-day: the usual logo gets the others. When one changes, so must
    // the days in config/custom/cron
    const string CHRISTMAS_FROM     = '12-01';
    const string CHRISTMAS_UNTIL    = '01-17';
    const string SPRING_FROM        = '03-20';
    const string SPRING_UNTIL       = '05-31';
    const string SUMMER_FROM        = '06-01';
    const string SUMMER_UNTIL       = '08-31';
    const string HALLOWEEN_FROM     = '10-24';
    const string HALLOWEEN_UNTIL    = '11-02';

    #[\Override]
    protected bool $allowDryRunOpt = true;


    public function __construct(#[Autowire('%kernel.project_dir%/public/')] protected string $webrootDir)
    {
        parent::__construct();
    }


    public function __invoke() : int
    {
        $isDryRun   = $this->isDryRun();
        $now        = now();
        $linkPath   = $this->webrootDir . static::LINK_PATH;
        $logoPath   = $this->webrootDir . static::getLogoPath($now);

        $this->fxTitle("🎄 Picking the logo of the season...");
        $this->fxOK("##" . $now->format('Y-m-d') . "## ➡ ##$logoPath##");

        if( !is_file($logoPath) ) {
            // linked all the same, by Zane's choice (2026-12-11): the file may come after the code
            $this->fxWarning("##$logoPath## doesn't exist: until it does, the logo is a broken image everywhere");
        }

        $this->fxTitle("🔗 Linking ##$linkPath##...");
        $this->fxInfo("Now: ##" . $this->getCurrentTarget($linkPath) . "##");

        if( is_link($linkPath) && readlink($linkPath) === $logoPath ) {

            $this->fxOK("Already linked: nothing to do");
            return $this->endWithSuccess();
        }

        if($isDryRun) {

            $this->fxInfo("Skipped: a dry run links nothing");
            return $this->endWithSuccess();
        }

        $this->swapLink($logoPath, $linkPath);
        $this->fxOK("Linked");

        return $this->endWithSuccess();
    }


    public static function getLogoPath(DateTimeImmutable $date) : string
    {
        // zero-padded, so the strings sort as the days do
        $monthDay = $date->format('m-d');

        return match(true) {
            // "or": Christmas runs across the end of the year
            $monthDay >= static::CHRISTMAS_FROM || $monthDay <= static::CHRISTMAS_UNTIL => static::LOGO_CHRISTMAS,
            $monthDay >= static::SPRING_FROM && $monthDay <= static::SPRING_UNTIL       => static::LOGO_SPRING,
            $monthDay >= static::SUMMER_FROM && $monthDay <= static::SUMMER_UNTIL       => static::LOGO_SUMMER,
            $monthDay >= static::HALLOWEEN_FROM && $monthDay <= static::HALLOWEEN_UNTIL => static::LOGO_HALLOWEEN,
            default => static::LOGO_DEFAULT
        };
    }


    protected function getCurrentTarget(string $linkPath) : string
    {
        if( is_link($linkPath) ) {
            return readlink($linkPath) ?: "a link that can't be read";
        }

        return file_exists($linkPath) ? "a file, not a link" : "no link";
    }


    /**
     * The new link is made aside, then renamed over the old one: rename() replaces it in one step, so a request never
     * finds the logo missing
     */
    protected function swapLink(string $targetPath, string $linkPath) : static
    {
        $filesystem     = new Filesystem();
        $tempLinkPath   = $linkPath . '.' . bin2hex(random_bytes(6)) . '.tmp';

        $filesystem->symlink($targetPath, $tempLinkPath);

        try {
            $filesystem->rename($tempLinkPath, $linkPath, true);

        } catch(IOException $ex) {

            $filesystem->remove($tempLinkPath);
            throw $ex;
        }

        return $this;
    }
}
