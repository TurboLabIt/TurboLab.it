<?php
namespace App\Tests\Editor;

use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;


/**
 * The arrow typed on the keyboard (->, --> or --->) becomes → on storage, in titles, bodies and abstracts, only with
 * a space on both sides and never inside a code block: what isn't a "menu -> item" arrow must stay as typed. The same
 * goes for the one that points left (<-, <-- or <---), which becomes ←.
 *
 * The cases that must stay come from the published articles (scanned on 2026-12-17): the number is the article's ID.
 *
 * @see \App\Service\TextProcessor::replaceWithRealSymbols()
 */
class RealSymbolsTest extends BaseT
{
    public static function plainTextProvider() : array
    {
        return [
            'one dash'                          => ['Apri Start -> Impostazioni ora', 'Apri Start → Impostazioni ora'],
            'two dashes'                        => ['Da Android 5.0.2 --> 5.1.1 subito', 'Da Android 5.0.2 → 5.1.1 subito'],
            'three dashes'                      => ['Apri Start ---> Impostazioni ora', 'Apri Start → Impostazioni ora'],
            'a whole path'                      => ['Start -> App -> App installate ok', 'Start → App → App installate ok'],
            'lowercase after the arrow (45)'    => ['Options -> Language -> italiano ok', 'Options → Language → italiano ok'],

            // Word turns -- into a dash while typing: the fine typography is normalized first
            'en dash'                           => ['Apri Start –> Impostazioni ora', 'Apri Start → Impostazioni ora'],
            'em dash'                           => ['Apri Start —> Impostazioni ora', 'Apri Start → Impostazioni ora'],
            'non-breaking spaces'               => ["Apri Start\u{00A0}->\u{00A0}Impostazioni ora", 'Apri Start → Impostazioni ora'],

            'no spaces stays (886)'             => ['Il redirect HTTP->HTTPS funziona', 'Il redirect HTTP->HTTPS funziona'],
            'no space before stays (1244)'      => ['Da Opzioni-> Contenuti si può', 'Da Opzioni-> Contenuti si può'],
            'no space after stays (1407)'       => ['Da Impostazioni ->Account si può', 'Da Impostazioni ->Account si può'],
            'double arrow stays (487)'          => ['Il cavo HDMI <-> HDMI si stacca', 'Il cavo HDMI <-> HDMI si stacca'],
            'long double arrow stays (3223)'    => ['Il cavo Type-C <--> Type-A corto', 'Il cavo Type-C <--> Type-A corto'],
            'glued double arrow stays (4439)'   => ['Associazioni articoli<->file perse', 'Associazioni articoli<->file perse'],
            'four dashes stay'                  => ['Apri Start ----> Impostazioni ora', 'Apri Start ----> Impostazioni ora'],
            'a lone greater-than stays'         => ['La prova: 10 > 5 - sempre > di 1', 'La prova: 10 > 5 - sempre > di 1'],

            'left, one dash (483)'              => ['Collega PC <- cavo HDMI -> TV ora', 'Collega PC ← cavo HDMI → TV ora'],
            'left, two dashes (1282)'           => ['Sfondo 1920x1080 <-- risoluzione FHD', 'Sfondo 1920x1080 ← risoluzione FHD'],
            'left, three dashes'                => ['Riavvia il PC <--- importante davvero', 'Riavvia il PC ← importante davvero'],
            'left, en dash'                     => ['Riavvia il PC <– importante davvero', 'Riavvia il PC ← importante davvero'],
            'left, em dash'                     => ['Riavvia il PC <— importante davvero', 'Riavvia il PC ← importante davvero'],
            'left, non-breaking spaces'         => ["Riavvia il PC\u{00A0}<-\u{00A0}importante davvero", 'Riavvia il PC ← importante davvero'],

            'left, no spaces stays'             => ['Il redirect HTTPS<-HTTP funziona', 'Il redirect HTTPS<-HTTP funziona'],
            'left, no space before stays (2814)'    => ['Passo 3: Riavvio (<-- importante!)', 'Passo 3: Riavvio (<-- importante!)'],
            'left, no space after stays'        => ['Se il valore è <-5 il disco è guasto', 'Se il valore è <-5 il disco è guasto'],
            'left, first in the line stays'     => ['<- Torna alla pagina precedente', '<- Torna alla pagina precedente'],
            'left, four dashes stay'            => ['Riavvia il PC <---- importante davvero', 'Riavvia il PC <---- importante davvero'],
            'a lone less-than stays'            => ['La prova: 1 < 5 - sempre < di 10', 'La prova: 1 < 5 - sempre < di 10'],
        ];
    }


    #[DataProvider('plainTextProvider')]
    public function testTheArrowBecomesASymbolOnlyBetweenTwoSpaces(string $input, string $expected) : void
    {
        $probe = bin2hex(random_bytes(4));

        $editor = static::getFactory()->createArticleEditor();
        $editor
            ->setTitle("$input $probe")
            ->setBody( '<p>' . static::toHtml($input) . '</p>' );

        $this->assertSame("$expected $probe", $editor->getTitle());
        $this->assertSame('<p>' . static::toHtml($expected) . '</p>', $editor->getBody());
        $this->assertSame(static::toHtml($expected), $editor->getEntity()->getAbstract());
    }


    public static function htmlProvider() : array
    {
        return [
            // where most arrows are: the menu paths that authors write with the editor's ISTR button
            'inline code, a menu path' => [
                '<p>Segui <code>Start -&gt; Impostazioni -&gt; Sistema</code></p>',
                '<p>Segui <code>Start → Impostazioni → Sistema</code></p>'
            ],
            'between two tags' => [
                '<p><strong>BIOS</strong> -&gt; <em>MBR</em></p>',
                '<p><strong>BIOS</strong> → <em>MBR</em></p>'
            ],
            'numeric references' => [
                '<p>Segui Start &#45;&#62; Impostazioni</p>',
                '<p>Segui Start → Impostazioni</p>'
            ],
            'numeric reference, en dash' => [
                '<p>Segui Start &#8211;&gt; Impostazioni</p>',
                '<p>Segui Start → Impostazioni</p>'
            ],

            'left, inline code' => [
                '<p>Scrivi <code>timeout = 30 &lt;-- secondi</code></p>',
                '<p>Scrivi <code>timeout = 30 ← secondi</code></p>'
            ],
            'left, between two tags' => [
                '<p><strong>TV</strong> &lt;- <em>PC</em></p>',
                '<p><strong>TV</strong> ← <em>PC</em></p>'
            ],
            'left, numeric references' => [
                '<p>Riavvia il PC &#60;&#45; importante</p>',
                '<p>Riavvia il PC ← importante</p>'
            ],
            'left, numeric reference, en dash' => [
                '<p>Riavvia il PC &lt;&#8211; importante</p>',
                '<p>Riavvia il PC ← importante</p>'
            ],

            // code, in a sentence: the start and the end of the <code> don't count as spaces
            'inline code, an identifier stays (4967)' => [
                '<p>Le opzioni (<code>ireq-&gt;ireq_opt</code>) passano al socket</p>',
                '<p>Le opzioni (<code>ireq-&gt;ireq_opt</code>) passano al socket</p>'
            ],
            'inline code, a template tag stays (523)' => [
                '<p><code>&lt;!-- ENDIF --&gt;</code> chiude il blocco</p>',
                '<p><code>&lt;!-- ENDIF --&gt;</code> chiude il blocco</p>'
            ],
            'inline code, the arrow itself stays (3363)' => [
                '<p>Il simbolo <code>-&gt;</code> fa parte della sintassi</p>',
                '<p>Il simbolo <code>-&gt;</code> fa parte della sintassi</p>'
            ],
            'left, inline code, the arrow itself stays (470)' => [
                '<p>Cliccare su <code>&lt;-</code> in alto a sinistra</p>',
                '<p>Cliccare su <code>&lt;-</code> in alto a sinistra</p>'
            ],

            // a code block is for what must stay as it is, spaces or not
            'code block stays (3363), the text around changes' => [
                '<p>Start -&gt; Esegui</p><pre><code>alias /var/lib/mysql/ -&gt; /media/sd/,</code></pre><p>File -&gt; Esci</p>',
                '<p>Start → Esegui</p><pre><code>alias /var/lib/mysql/ -&gt; /media/sd/,</code></pre><p>File → Esci</p>'
            ],
            'code block with a language stays (5028)' => [
                '<pre><code class="language-php">fn() =&gt; $delay -&gt; seconds --&gt; 0</code></pre>',
                '<pre><code class="language-php">fn() =&gt; $delay -&gt; seconds --&gt; 0</code></pre>'
            ],

            'left, code block stays, the text around changes' => [
                '<p>PC &lt;- TV</p><pre><code>media &lt;- mean(x) &lt;-- nota</code></pre><p>TV &lt;- PC</p>',
                '<p>PC ← TV</p><pre><code>media &lt;- mean(x) &lt;-- nota</code></pre><p>TV ← PC</p>'
            ],

            // the --> that closes a comment isn't an arrow: without it, HTMLPurifier drops all the text that follows
            'an HTML comment takes no text with it' => [
                '<p>Prima</p><!-- nota --> <p>Start -&gt; Esegui</p>',
                '<p>Prima</p><p>Start → Esegui</p>'
            ],
        ];
    }


    #[DataProvider('htmlProvider')]
    public function testTheArrowInTheMarkup(string $input, string $expected) : void
    {
        $this->assertSame($expected, $this->processBody($input));

        // the next save of the same article changes nothing more
        $this->assertSame($expected, $this->processBody($expected));
    }


    /** An old title with the typed arrow gets the symbol at its next save: the article's address must not move. */
    public function testTheSymbolDoesNotChangeTheArticleAddress() : void
    {
        $urlGenerator = static::getFactory()->getArticleUrlGenerator();

        $this->assertSame('http-https-redirect', $urlGenerator->slugify('Da HTTP -> HTTPS: redirect'));
        $this->assertSame('http-https-redirect', $urlGenerator->slugify('Da HTTP → HTTPS: redirect'));
    }


    /** The address drops what looks like a tag: with a typed <- in the title, all that follows it ("https" only). */
    public function testTheLeftArrowDoesNotCutTheArticleAddress() : void
    {
        $title = static::getFactory()->createArticleEditor()->setTitle('Da HTTPS <- HTTP: redirect')->getTitle();

        $this->assertSame('https-http-redirect', static::getFactory()->getArticleUrlGenerator()->slugify($title));
    }


    /** text as the editor sends it in the body */
    protected static function toHtml(string $text) : string { return htmlspecialchars($text, ENT_NOQUOTES); }


    /** Nothing is persisted: setBody() only rewrites the in-memory entity, save() is never called. */
    private function processBody(string $rawBody) : string
    {
        $editor = static::getFactory()->createArticleEditor();

        $editor
            ->setTitle('Real symbols probe ' . bin2hex(random_bytes(4)))
            ->setBody($rawBody);

        return (string)$editor->getBody();
    }
}
