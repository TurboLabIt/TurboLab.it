<?php
namespace App\Service;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Component\String\TruncateMode;

use function Symfony\Component\String\u;


/**
 * The commit the site runs, as scripts/server-info-dump.sh writes it at every deploy and every hour:
 * `git log -1 --format='%H%n%h%n%cI%n%s'`, one line each for the hash, the short hash, the date and the subject
 * (git joins a subject on more lines into one)
 */
final readonly class GitCommit
{
    const string GITHUB_COMMIT_URL      = 'https://github.com/TurboLabIt/TurboLab.it/commit/';
    // the subjects run to thousands of characters (median 470 in 2026): the link leads to the whole message
    const int MESSAGE_EXCERPT_LENGTH    = 200;


    public function __construct(
        public string $hash, public string $shortHash, public DateTimeImmutable $date, public string $message
    ) {}


    /** null for anything else: the format before 2026-11-30 (the short hash only), an error of git's, an empty file */
    public static function fromDump(string $dump) : ?self
    {
        $arrLines = explode("\n", $dump, 4);
        if( count($arrLines) < 4 ) {
            return null;
        }

        [$hash, $shortHash, $date, $message] = $arrLines;

        $date = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $date);

        if(
            !preg_match('/^[0-9a-f]{40,}$/', $hash) || $shortHash === '' || !str_starts_with($hash, $shortHash) ||
            $date === false
        ) {
            return null;
        }

        return new self($hash, $shortHash, $date, trim($message));
    }


    public function getUrl() : string { return self::GITHUB_COMMIT_URL . $this->hash; }


    public function getMessageExcerpt() : string
    {
        return u($this->message)->truncate(self::MESSAGE_EXCERPT_LENGTH, '…', TruncateMode::WordBefore)->toString();
    }
}
