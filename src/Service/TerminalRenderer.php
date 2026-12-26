<?php
namespace App\Service;

use DOMElement;


/**
 * The window readers see in place of a terminal (the editor's "Terminale" button), which is stored as
 * <pre><code class="language-shell">, plain text with a <kbd> around what is typed.
 *
 * The <kbd> alone tells a command from the output: nothing is guessed here. The prompt is only shortened, to its sign and
 * the directory: who the author's user is, and what their PC is called, says nothing to a reader.
 *
 * @see assets/js/ckeditor-plugins/terminal-session.js the same reading of the lines, for who writes
 */
class TerminalRenderer
{
    // what is typed after this is a command; after anything else ("Continue? [Y/n] ") it's an answer. So it is after ">>"
    // alone, which is how a script asks
    const string REGEX_BEFORE_COMMAND   = '/^(?!\s*>>\s*$)(?:.*[$#%>❯]\s*)?$/u';

    // the first of the two lines of Kali's prompt, with the directory
    const string REGEX_PROMPT_HEADER    = '/^┌──.*?(?:-\[(?<directory>.*)\])?\s*$/u';

    const string REGEX_PROMPT_UNIX      =
        '/^(?<env>\([\w.-]+\)\s)?\[?[\w.-]+@[\w.-]+[: ]?(?<directory>[^$#%>\]]*)\]?(?<sign>[$#%>])$/u';

    // a prompt with nothing after it, as the last line of a copied session is
    const string REGEX_IDLE_PROMPT      =
        '/^(?:(?:\([\w.-]+\)\s)?\[?[\w.-]+@[\w.-]+(?:[: ][^$#%>]*)?[$#%>]|└─[$#]|PS [^>]*>|[A-Za-z]:\\\\[^>]*>)\s*$/u';


    /** An empty string if there is nothing to show */
    public function render(DOMElement $code) : string
    {
        $arrSteps = $this->buildSteps( $this->readLines($code) );
        if( empty($arrSteps) ) {
            return '';
        }

        $firstPrompt = array_find($arrSteps, fn(array $step) : bool => $step['command'] !== null)['prompt'] ?? '';

        $title = match(true) {
            str_starts_with($firstPrompt, 'PS ')                => 'PowerShell',
            preg_match('/^[A-Za-z]:/', $firstPrompt) === 1      => 'Prompt dei comandi',
            default                                             => 'Terminale'
        };

        return
            '<div class="tli-terminal"><div class="tli-terminal-title">' . $title . '</div>' .
            implode('', array_map($this->renderStep(...), $arrSteps)) .
            '</div>';
    }


    /**
     * Each line is a list of its pieces, in order: what is typed and what is not
     * @return list<list<array{text: string, typed: bool}>>
     */
    protected function readLines(DOMElement $code) : array
    {
        $arrLines = [[]];

        foreach($code->childNodes as $node) {
            foreach( explode("\n", $node->textContent) as $i => $text ) {

                if( $i > 0 ) {
                    $arrLines[] = [];
                }

                if( $text !== '' ) {
                    $arrLines[ array_key_last($arrLines) ][] = ['text' => $text, 'typed' => $node->nodeName === 'kbd'];
                }
            }
        }

        return $arrLines;
    }


    /**
     * A step is a command with its output. Lines before the first command are a step without a command
     * @param list<list<array{text: string, typed: bool}>> $arrLines
     * @return list<array{prompt: string, directory: ?string, command: ?string, output: list<string>}>
     */
    protected function buildSteps(array $arrLines) : array
    {
        $arrSteps       = [ $this->newStep() ];
        $previousText   = '';
        $isInCommand    = false;

        foreach($arrLines as $arrPieces) {

            $current    = array_key_last($arrSteps);
            $text       = implode('', array_column($arrPieces, 'text'));
            $typedFrom  = array_find_key($arrPieces, fn(array $piece) : bool => $piece['typed']);
            $before     = implode('', array_column( array_slice($arrPieces, 0, $typedFrom ?? 0), 'text' ));
            $typed      = mb_substr($text, mb_strlen($before));
            $isTyped    = $typedFrom !== null && array_last($arrPieces)['typed'];

            if( $isTyped && $before === '' && $isInCommand && str_ends_with($previousText, '\\') ) {

                $arrSteps[$current]['command'] .= "\n" . $typed;

            } elseif( $isTyped && preg_match(static::REGEX_BEFORE_COMMAND, $before) === 1 ) {

                $directory = str_starts_with($before, '└─') ? $this->takePromptHeader($arrSteps[$current]['output']) : null;
                $arrSteps[] = $this->newStep($before, $directory, $typed);
                $isInCommand = true;

            } elseif( $typedFrom === null && preg_match(static::REGEX_IDLE_PROMPT, $text) === 1 ) {

                if( str_starts_with($text, '└─') ) {
                    $this->takePromptHeader($arrSteps[$current]['output']);
                }

                $isInCommand = false;

            } else {

                $arrSteps[$current]['output'][] = $this->renderOutputLine($arrPieces);
                $isInCommand = false;
            }

            $previousText = $text;
        }

        foreach($arrSteps as $i => $step) {
            $arrSteps[$i]['output'] = $this->trimBlankLines($step['output']);
        }

        return array_values( array_filter(
            $arrSteps, fn(array $step) : bool => $step['command'] !== null || !empty($step['output'])
        ) );
    }


    /** @return array{prompt: string, directory: ?string, command: ?string, output: list<string>} */
    protected function newStep(string $prompt = '', ?string $directory = null, ?string $command = null) : array
    {
        return ['prompt' => $prompt, 'directory' => $directory, 'command' => $command, 'output' => []];
    }


    /**
     * The first line of Kali's prompt was read as output of the command before: it isn't
     * @param list<string> $arrOutput
     */
    protected function takePromptHeader(array &$arrOutput) : ?string
    {
        if( preg_match(static::REGEX_PROMPT_HEADER, (string)array_last($arrOutput), $arrMatches) !== 1 ) {
            return null;
        }

        array_pop($arrOutput);
        return html_entity_decode($arrMatches['directory'] ?? '', ENT_QUOTES | ENT_HTML5);
    }


    /** @param list<array{text: string, typed: bool}> $arrPieces */
    protected function renderOutputLine(array $arrPieces) : string
    {
        $html = '';
        foreach($arrPieces as $piece) {

            $text = htmlspecialchars($piece['text']);
            $html .= $piece['typed'] ? "<kbd>$text</kbd>" : $text;
        }

        return trim($html) === '[...]' ? '<span class="tli-terminal-cut">[...]</span>' : $html;
    }


    /**
     * @param list<string> $arrLines
     * @return list<string>
     */
    protected function trimBlankLines(array $arrLines) : array
    {
        while( !empty($arrLines) && trim( array_first($arrLines) ) === '' ) {
            array_shift($arrLines);
        }

        while( !empty($arrLines) && trim( array_last($arrLines) ) === '' ) {
            array_pop($arrLines);
        }

        return $arrLines;
    }


    /** @param array{prompt: string, directory: ?string, command: ?string, output: list<string>} $step */
    protected function renderStep(array $step) : string
    {
        $html = '<div class="tli-terminal-step">';

        if( $step['command'] !== null ) {
            $html .=
                '<div class="tli-terminal-command">' .
                    '<span class="tli-terminal-prompt" aria-hidden="true">' . $this->renderPrompt($step) . '</span>' .
                    '<kbd>' . $this->renderCommand($step['command']) . '</kbd>' .
                    '<button type="button" class="tli-terminal-copy" title="Copia il comando" aria-label="Copia il comando"></button>' .
                '</div>';
        }

        if( !empty($step['output']) ) {
            $html .= '<samp class="tli-terminal-output">' . implode("\n", $step['output']) . '</samp>';
        }

        return $html . '</div>';
    }


    /**
     * A long command wraps between two words. Browsers also break a line after a hyphen, and "-" at the end of a line with
     * "NoRestart" on the next one reads as if a space had to be typed in between: each word they could split is kept in
     * one piece (article.css). It takes a line of its own if it has to, and is split only when it's longer than that
     */
    protected function renderCommand(string $command) : string
    {
        return preg_replace_callback(
            '/\S+/u',
            fn(array $arrMatches) : string => preg_match('/^[\p{L}\p{N}]+$/u', $arrMatches[0]) === 1
                ? $arrMatches[0] : '<span>' . htmlspecialchars($arrMatches[0]) . '</span>',
            $command
        );
    }


    /** @param array{prompt: string, directory: ?string, command: ?string, output: list<string>} $step */
    protected function renderPrompt(array $step) : string
    {
        $prompt = trim($step['prompt']);
        if( $prompt === '' ) {
            return '';
        }

        $sign       = mb_substr($prompt, -1);
        $directory  = $step['directory'];

        if( $directory === null && preg_match(static::REGEX_PROMPT_UNIX, $prompt, $arrMatches) === 1 ) {

            // the Python virtual environment is part of the instructions, unlike the user's name
            $directory = trim($arrMatches['directory']);
            $directory = trim( $arrMatches['env'] . ($directory === '~' ? '' : $directory) );

        } elseif( $directory === null && $sign === '>' ) {

            $directory = mb_substr($prompt, 0, -1);
        }

        $html = in_array($directory, [null, '', '~'], true)
            ? '' : '<span class="tli-terminal-directory">' . htmlspecialchars($directory) . '</span>';

        return $html . '<span class="tli-terminal-sign">' . htmlspecialchars($sign) . '</span>';
    }
}
