/**
 * What the lines of a terminal session are. The prompt only PROPOSES what was typed, when a session enters the editor
 * (proposeTyped); from then on the author's decision counts, stored as a <kbd> around what is typed (readLines).
 */

// the first of the two lines of Kali's prompt
const PROMPT_HEADER = /^┌──/;

// enough on their own, on any line
const SURE_PROMPTS = [
    // zane@ubuntu:~$   [root@srv ~]#   (venv) zane@ubuntu:~$
    /^((?:\([\w.-]+\)\s)?\[?[\w.-]+@[\w.-]+(?:[: ][^$#%>]*)?[$#%>]\s)/,
    // Kali, second line
    /^(└─[$#]\s)/,
    // PowerShell, Command Prompt
    /^(PS [^>]*>\s?)/, /^([A-Za-z]:\\[^>]*>)/,
    // mysql>   MariaDB [(none)]>   bash-5.2$   / # (Alpine)
    /^((?:mysql|MariaDB \[[^\]]*\]|sqlite|bash-[\d.]+|sh-[\d.]+|\/[\w./-]*)\s?[$#>]\s)/
];

// they count only in a session whose first line has the same one: a ">" or a "$" can start a line of output too
const WEAK_PROMPTS = [/^(\$\s)/, /^(>>>\s)/, /^(❯\s)/, /^(%\s)/, /^(>\s)/];

// root's bare prompt is also how a comment starts: only the first line is proposed, the author marks the others
const ROOT_PROMPT = /^(#\s)/;

// Continue? [Y/n] Y
const ANSWER = /^(.*(?:\[[YySs]\/[Nn]\]|\([YySs]\/[Nn]\))[:?]?\s+)\S{1,3}$/;

// ">>" alone is how a script asks: what is typed there is an answer
const QUESTION = /^\s*>>\s+/;

// the same test is in TerminalRenderer.php: what the editor shows as a command, readers get as a command
const BEFORE_A_COMMAND = /^(?!\s*>>\s*$)(?:.*[$#%>❯]\s*)?$/;


/** The length of the prompt `line` starts with, according to `patterns`; -1 if none does */
function matchPrompt(patterns, line)
{
    for( const pattern of patterns ) {

        // a prompt at the end of a line may have lost its last space
        const match = (line + ' ').match(pattern);
        if( match ) {
            return Math.min(match[1].length, line.length);
        }
    }

    return -1;
}


export const isPromptHeader = line => PROMPT_HEADER.test(line);

export const hasRootPrompt = line => ROOT_PROMPT.test(line);

export const startsWithSurePrompt = line => matchPrompt(SURE_PROMPTS, line) >= 0;

/** The length of the prompt of a line the author marked as typed: here a bare # is enough, it was their decision */
export const promptLength = line => Math.max(0, matchPrompt([...SURE_PROMPTS, ...WEAK_PROMPTS, ROOT_PROMPT], line));


/** Where what is typed starts in a line the author marks: after its prompt, a script's ">>" or the indentation */
export const typedStart = line => promptLength(line) || line.match(QUESTION)?.[0].length || line.match(/^\s*/)[0].length;


/** For each line of a session, the character what was typed starts from; -1 if nothing was typed there */
export function proposeTyped(text)
{
    const lines         = text.split('\n');
    const firstIndex    = lines.findIndex(line => line.trim() && !isPromptHeader(line));
    const firstLine     = lines[firstIndex] ?? '';
    const weakPrompt    = WEAK_PROMPTS.find(pattern => pattern.test(firstLine));

    let continues = false;

    return lines.map((line, i) => {

        if( continues ) {
            continues = line.endsWith('\\');
            return 0;
        }

        let from = matchPrompt([...SURE_PROMPTS, ...(weakPrompt ? [weakPrompt] : [])], line);

        if( from < 0 && i === firstIndex && hasRootPrompt(line) ) {
            from = matchPrompt([ROOT_PROMPT], line);
        }

        if( from >= 0 ) {
            continues = line.endsWith('\\');
            return from;
        }

        return line.match(ANSWER)?.[1].length ?? -1;
    });
}


/**
 * From pieces of text { text, typed } to lines { text, start, typedFrom, kind }: `start` is the offset of the line in the
 * whole text, `typedFrom` where the typed part begins in the line (-1: nowhere), `kind` one of command, continuation
 * (after a line that ends with a backslash), answer, header, idle (a prompt with nothing after it), output
 */
export function readLines(pieces)
{
    const newLine = start => ({ text: '', start, typedFrom: -1, typedTo: -1 });
    const lines = [newLine(0)];
    let offset = 0;

    for( const { text, typed } of pieces ) {

        text.split('\n').forEach((part, i) => {

            if( i > 0 ) {
                offset++;
                lines.push( newLine(offset) );
            }

            const line = lines.at(-1);

            if( typed && part ) {
                line.typedFrom  = line.typedFrom < 0 ? line.text.length : line.typedFrom;
                line.typedTo    = line.text.length + part.length;
            }

            line.text += part;
            offset += part.length;
        });
    }

    lines.forEach((line, i) => {

        const previous = lines[i - 1];
        line.kind = readKind(line, previous);

        if( line.kind === 'command' && line.text.startsWith('└─') && previous && isPromptHeader(previous.text) ) {
            previous.kind = 'header';
        }
    });

    return lines;
}


function readKind(line, previous)
{
    if( line.typedFrom < 0 ) {
        return line.text && matchPrompt(SURE_PROMPTS, line.text) === line.text.length ? 'idle' : 'output';
    }

    if( line.typedTo !== line.text.length ) {
        return 'answer';
    }

    const continues = previous && ['command', 'continuation'].includes(previous.kind) && previous.text.endsWith('\\');
    if( line.typedFrom === 0 && continues ) {
        return 'continuation';
    }

    return BEFORE_A_COMMAND.test( line.text.slice(0, line.typedFrom) ) ? 'command' : 'answer';
}
