<?php
namespace App\Tests\Editor;

use App\Service\HtmlProcessorForDisplay;
use App\Service\HtmlProcessorForStorage;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;


/**
 * A terminal session of an article (the editor's "Terminale" button): stored as a code block with a <kbd> around what is
 * typed, shown to readers as a window. The <kbd> is the author's decision and the only thing that tells a command from
 * the output: a prompt alone, or a comment that starts with #, must never become a command by itself.
 *
 * @see assets/js/ckeditor-plugins/terminal.js what the editor sends
 * @see \App\Service\HtmlProcessorForStorage::TERMINAL_LANGUAGE
 * @see \App\Service\TerminalRenderer
 */
class TerminalTest extends BaseT
{
    public static function sessionsProvider() : array
    {
        return [
            'Ubuntu, with an answer' => [
                "zane@ubuntu:~$ <kbd>sudo apt install nginx</kbd>\nInstalling:\n  nginx\n\nContinue? [Y/n] <kbd>Y</kbd>\n" .
                "zane@ubuntu:/etc/nginx$ <kbd>nginx -v</kbd>\nnginx version: nginx/1.28.3 (Ubuntu)"
            ],
            'root, with the comments of a file' => [
                "# <kbd>head -2 /etc/hosts.allow</kbd>\n# /etc/hosts.allow: list of hosts\n#                   See the manual\n# <kbd>whoami</kbd>\nroot"
            ],
            'Kali' => [
                "┌──(kali㉿kali)-[~]\n└─$ <kbd>cd /tmp</kbd>\n\n┌──(kali㉿kali)-[/tmp]\n└─$ <kbd>pwd</kbd>\n/tmp"
            ],
            'PowerShell' => ["PS C:\\Users\\Zane&gt; <kbd>Get-Date &gt; ora.txt</kbd>\nPS C:\\Users\\Zane&gt;"],
            'two lines' => ["$ <kbd>docker run \\</kbd>\n<kbd>  --name web nginx</kbd>\n5f0c"],
            'a script that asks' => [
                "zane@minipc:~$ <kbd>sudo bash wifi-setup.sh</kbd>\nType the name of your network:\n&gt;&gt; <kbd>TurboLab.it</kbd>\n" .
                "Another network?\n&gt;&gt;\nIs that all? [Y/n]\n&gt;&gt; <kbd>Y</kbd>\nDONE"
            ],
        ];
    }


    #[DataProvider('sessionsProvider')]
    public function testASessionIsStoredAsItIsAndStaysTheSame(string $session) : void
    {
        $terminal = $this->buildTerminal($session);
        $storedOnce = $this->store("<p>Prima  del terminale</p>$terminal<p>Dopo</p>");

        $this->assertStringContainsString($terminal, $storedOnce, 'The session changed when it was saved');
        $this->assertStringContainsString('<p>Prima del terminale</p>', $storedOnce);
        $this->assertSame($storedOnce, $this->store($storedOnce));
    }


    public function testKbdIsDroppedOutsideATerminalAndCarriesNoAttribute() : void
    {
        $stored = $this->store(
            '<p>Premi <kbd>Ctrl</kbd> ora</p>' .
            '<pre><code class="language-bash">ls <kbd>-l</kbd></code></pre>' .
            '<pre><code class="language-shell">$ <kbd onclick="alert(1)" class="language-shell">id</kbd><kbd><script>alert(2)</script></kbd></code></pre>'
        );

        $this->assertStringContainsString('<p>Premi Ctrl ora</p>', $stored);
        $this->assertStringContainsString('<pre><code class="language-bash">ls -l</code></pre>', $stored);
        $this->assertStringContainsString('<pre><code class="language-shell">$ <kbd>id</kbd></code></pre>', $stored);
        $this->assertStringNotContainsString('alert', $stored);
    }


    public function testReadersGetAStepForEachCommand() : void
    {
        $Crawler = $this->render(static::sessionsProvider()['Ubuntu, with an answer'][0]);

        $this->assertSame(['sudo apt install nginx', 'nginx -v'], $this->texts($Crawler, '.tli-terminal-command kbd'));
        $this->assertSame(['$', '/etc/nginx$'], $this->texts($Crawler, '.tli-terminal-prompt'), "The author's user and PC are no use to a reader");
        $this->assertSame(
            ["Installing:\n  nginx\n\nContinue? [Y/n] Y", 'nginx version: nginx/1.28.3 (Ubuntu)'],
            $this->texts($Crawler, '.tli-terminal-output')
        );
        $this->assertSame(['Y'], $this->texts($Crawler, '.tli-terminal-output kbd'));
        $this->assertSame(['Terminale'], $this->texts($Crawler, '.tli-terminal-title'));
    }


    // a bare # is root's prompt and the start of a comment: only the <kbd> tells them apart
    public function testACommentIsNotACommand() : void
    {
        $Crawler = $this->render(static::sessionsProvider()['root, with the comments of a file'][0]);

        $this->assertSame(['head -2 /etc/hosts.allow', 'whoami'], $this->texts($Crawler, '.tli-terminal-command kbd'));
        $this->assertSame(
            ["# /etc/hosts.allow: list of hosts\n#                   See the manual", 'root'],
            $this->texts($Crawler, '.tli-terminal-output')
        );
    }


    // ">>" alone is how a script asks: a reader who copied the answer as a command would run the name of a network
    public function testAnAnswerToAScriptIsNotACommand() : void
    {
        $Crawler = $this->render(static::sessionsProvider()['a script that asks'][0]);

        $this->assertSame(['sudo bash wifi-setup.sh'], $this->texts($Crawler, '.tli-terminal-command kbd'));
        $this->assertSame(['TurboLab.it', 'Y'], $this->texts($Crawler, '.tli-terminal-output kbd'));
        $this->assertSame(
            ["Type the name of your network:\n>> TurboLab.it\nAnother network?\n>>\nIs that all? [Y/n]\n>> Y\nDONE"],
            $this->texts($Crawler, '.tli-terminal-output')
        );

        // Python's prompt has one more
        $Crawler = $this->render("&gt;&gt;&gt; <kbd>1 + 1</kbd>\n2");
        $this->assertSame(['1 + 1'], $this->texts($Crawler, '.tli-terminal-command kbd'));
    }


    public function testKaliPromptTakesTwoLines() : void
    {
        $Crawler = $this->render(static::sessionsProvider()['Kali'][0]);

        $this->assertSame(['cd /tmp', 'pwd'], $this->texts($Crawler, '.tli-terminal-command kbd'));
        $this->assertSame(['$', '/tmp$'], $this->texts($Crawler, '.tli-terminal-prompt'));
        $this->assertSame(['/tmp'], $this->texts($Crawler, '.tli-terminal-output'), "A line of the prompt was shown as output");
    }


    public function testWindowsPromptAndACommandOnTwoLines() : void
    {
        $Crawler = $this->render(static::sessionsProvider()['PowerShell'][0]);

        $this->assertSame(['PowerShell'], $this->texts($Crawler, '.tli-terminal-title'));
        $this->assertSame(['Get-Date > ora.txt'], $this->texts($Crawler, '.tli-terminal-command kbd'));
        $this->assertCount(0, $Crawler->filter('.tli-terminal-output'), 'The idle prompt at the end is not output');

        $Crawler = $this->render(static::sessionsProvider()['two lines'][0]);
        $this->assertSame(["docker run \\\n  --name web nginx"], $this->texts($Crawler, '.tli-terminal-command kbd'));
    }


    // "-" at the end of a line and "NoRestart" on the next one would be typed with a space in between. What is copied is
    // the text of the <kbd>: it must stay the command, to the last space
    public function testAWordOfACommandIsKeptInOnePiece() : void
    {
        $command    = "Enable-Feature  -NoRestart \\\n  --name=a&b <x>";
        $Crawler    = $this->render('PS C:\\&gt; <kbd>' . htmlspecialchars($command) . "</kbd>\n-NoRestart");

        $this->assertSame([$command], $this->texts($Crawler, '.tli-terminal-command kbd'));
        $this->assertSame(
            ['Enable-Feature', '-NoRestart', '\\', '--name=a&b', '<x>'], $this->texts($Crawler, '.tli-terminal-command kbd span')
        );
        $this->assertCount(0, $Crawler->filter('.tli-terminal-output span'), "An output line doesn't wrap");
    }


    public function testTheOutputCanNotInjectMarkup() : void
    {
        $html = $this->display('$ <kbd>echo "&lt;img src=x&gt;"</kbd>' . "\n&lt;script&gt;alert(1)&lt;/script&gt; &amp;amp;");

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertSame(
            ['<script>alert(1)</script> &amp;'], $this->texts(new Crawler($html), '.tli-terminal-output')
        );
    }


    // the editor and the RSS feed get the <pre>; other code blocks, and the rest of the page, are never touched
    public function testOnlyTerminalsBecomeWindows() : void
    {
        $rest = '<p>È così: a &amp; b</p><pre><code class="language-bash">$ ls</code></pre><pre><code>$ ls</code></pre>';
        $html = new HtmlProcessorForDisplay( static::getFactory() )->renderTerminals($rest . $this->buildTerminal('$ <kbd>ls</kbd>'));

        $this->assertStringStartsWith($rest . '<div class="tli-terminal">', $html);

        $empty = $this->buildTerminal('');
        $this->assertSame($empty, new HtmlProcessorForDisplay( static::getFactory() )->renderTerminals($empty));
    }


    // a guide's numbered steps go on after the terminal of one of them
    public function testATerminalStaysInItsStep() : void
    {
        $steps  = '<ol><li><p>Apri il terminale:</p>%s</li><li>Riavvia</li></ol>';
        $stored = $this->store( sprintf($steps, $this->buildTerminal('$ <kbd>ls</kbd>')) );
        $this->assertStringContainsString( sprintf($steps, $this->buildTerminal('$ <kbd>ls</kbd>')), $stored );

        $Crawler = new Crawler( new HtmlProcessorForDisplay( static::getFactory() )->renderTerminals($stored) );
        $this->assertCount(2, $Crawler->filter('ol > li'));
        $this->assertSame(['ls'], $this->texts($Crawler, 'ol > li:first-child > .tli-terminal kbd'));
    }


    private function buildTerminal(string $session) : string
    {
        return '<pre><code class="language-' . HtmlProcessorForStorage::TERMINAL_LANGUAGE . '">' . $session . '</code></pre>';
    }


    private function display(string $session) : string
    {
        return new HtmlProcessorForDisplay( static::getFactory() )->renderTerminals( $this->buildTerminal($session) );
    }


    private function render(string $session) : Crawler { return new Crawler( $this->display($session) ); }


    /** @return list<string> */
    private function texts(Crawler $Crawler, string $selector) : array
    {
        return $Crawler->filter($selector)->each( fn(Crawler $node) : string => $node->text(null, false) );
    }


    /** Nothing is persisted: setBody() only rewrites the in-memory entity, save() is never called */
    private function store(string $rawBody) : string
    {
        $editor = static::getFactory()->createArticleEditor();

        $editor
            ->setTitle('Terminal probe ' . bin2hex(random_bytes(4)))
            ->setBody($rawBody);

        return (string)$editor->getBody();
    }
}
