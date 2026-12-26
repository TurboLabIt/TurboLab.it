import {
    Plugin, Command, ButtonView, LabelView, CodeBlock, MouseObserver, WidgetToolbarRepository, Collection, UIModel,
    IconReturnArrow, createDropdown, addListToDropdown
} from 'ckeditor5';

import {
    hasRootPrompt, isPromptHeader, promptLength, proposeTyped, readLines, startsWithSurePrompt
} from './terminal-session';

/**
 * "Terminale" button: a terminal session, as text. It is a code block whose language is TERMINAL_LANGUAGE, with a <kbd>
 * around what is typed: <pre><code class="language-shell">$ <kbd>whoami</kbd>. The window around it is only a matter
 * of style here (article-edit-ckeditor.css); readers get theirs from the server (TerminalRenderer.php).
 *
 * The prompt proposes what is typed, the author decides ("Riga digitata", Ctrl+Enter). Marking a line never changes its
 * text: a comment that starts with # keeps it.
 */

// HtmlProcessorForStorage::TERMINAL_LANGUAGE
export const TERMINAL_LANGUAGE = 'shell';

const TYPED = 'tliTyped';

const PROMPTS = {
    'Linux o Mac':          '$ ',
    'Linux come root':      '# ',
    'PowerShell':           'PS C:\\> ',
    'Prompt dei comandi':   'C:\\>'
};

// what the clipboard holds of a page or of this very editor, never of a terminal: it's more than a session
const FORMATTED_HTML = /<(?:pre|code|h[1-6]|li|table)\b/i;

const isTerminal = node => !!node?.is('element', 'codeBlock') && node.getAttribute('language') === TERMINAL_LANGUAGE;


class TliTerminalEditing extends Plugin {
    static get pluginName() { return 'TliTerminalEditing'; }

    static get requires() { return [CodeBlock]; }

    init() {
        const editor = this.editor;
        const model = editor.model;

        // what the toolbar shows about the terminal the cursor is in
        this.set('summary', '');

        model.schema.extend('$text', { allowAttributes: TYPED });
        // the items of a schema context have a name and attributes, but they aren't nodes: no is()
        model.schema.addAttributeCheck(context => {
            const parent = context.getItem(context.length - 2);
            if( parent?.name !== 'codeBlock' || parent.getAttribute('language') !== TERMINAL_LANGUAGE ) {
                return false;
            }
        }, TYPED);

        editor.conversion.for('upcast').elementToAttribute({
            view: 'kbd',
            model: { key: TYPED, value: true }
        });

        editor.conversion.for('downcast').attributeToElement({
            model: TYPED,
            view: (value, { writer }) => value ? writer.createAttributeElement('kbd', {}, { priority: 15 }) : null
        });

        // the strip behind a command and the colour of its prompt: markers of the editing view, never stored
        editor.conversion.for('editingDowncast').markerToHighlight({
            model: 'tliTerminalCommand',
            view: { classes: ['tli-terminal-edit-command'], priority: 5 }
        });

        editor.conversion.for('editingDowncast').markerToHighlight({
            model: 'tliTerminalPrompt',
            view: { classes: ['tli-terminal-edit-prompt'], priority: 20 }
        });

        model.document.registerPostFixer(writer => this.fixTyped(writer));
        model.document.on('change:data', () => this.typeAfterPrompt());
        model.document.on('change', () => this.refreshView());

        editor.commands.add('tliTerminal', new TliTerminalCommand(editor));
        editor.commands.add('tliTerminalTyped', new TliTerminalTypedCommand(editor));
        editor.commands.add('tliTerminalPrompt', new TliTerminalPromptCommand(editor));

        editor.keystrokes.set('Ctrl+Enter', (event, cancel) => {
            if( this.getCurrent() ) {
                editor.execute('tliTerminalTyped');
                cancel();
            }
        });

        this.listenTo(editor.editing.view.document, 'clipboardInput', (evt, data) => this.paste(evt, data), { priority: 'high' });
    }


    /** The terminal the cursor is in */
    getCurrent() {
        const parent = this.editor.model.document.selection.getFirstPosition()?.parent;
        return isTerminal(parent) ? parent : null;
    }


    getLines(terminal) {
        return readLines( [...terminal.getChildren()].map(node =>
            node.is('$text') ? { text: node.data, typed: node.hasAttribute(TYPED) } : { text: '\n', typed: false }
        ) );
    }


    /** The line the selection starts from, and those it touches */
    getCurrentLine() {
        const offset = this.editor.model.document.selection.getFirstPosition().offset;
        return this.getLines( this.getCurrent() ).findLast(line => line.start <= offset);
    }

    getSelectedLines() {
        const terminal = this.getCurrent();
        const { start, end } = this.editor.model.document.selection.getFirstRange();
        const endOffset = end.parent === terminal ? end.offset : terminal.maxOffset;

        return this.getLines(terminal)
            .filter(line => line.start <= endOffset && line.start + line.text.length >= start.offset);
    }


    /** A range of the model, in a terminal, from two offsets */
    createRange(terminal, from, to) {
        const model = this.editor.model;
        return model.createRange( model.createPositionAt(terminal, from), model.createPositionAt(terminal, to) );
    }


    markLine(writer, terminal, line, from) {
        if( from >= 0 && from < line.text.length ) {
            writer.setAttribute(
                TYPED, true, this.createRange(terminal, line.start + from, line.start + line.text.length)
            );
        }
    }


    /** The text of a session, line by line, with what is typed as proposed; `forceFirst` overrides it for the first line */
    appendSession(writer, parent, text, forceFirst) {
        const proposal = proposeTyped(text);

        text.split('\n').forEach((line, i) => {

            const from = i === 0 && forceFirst !== undefined ? forceFirst : proposal[i];

            if( i > 0 ) {
                writer.appendElement('softBreak', parent);
            }

            const output = from < 0 ? line : line.slice(0, from);
            if( output ) {
                writer.appendText(output, parent);
            }

            if( from >= 0 && line.length > from ) {
                writer.appendText(line.slice(from), { [TYPED]: true }, parent);
            }
        });
    }


    /**
     * A session copied from a terminal: on an empty line it becomes a terminal, if its first line has a prompt that can't
     * be anything else (Ctrl+Z brings the text back). In a terminal, it's text like any other
     */
    paste(evt, data) {
        if( data.method !== 'paste' ) {
            return;
        }

        const text = data.dataTransfer.getData('text/plain').replace(/\r/g, '').replace(/^\n+|\s+$/g, '');
        if( !text ) {
            return;
        }

        if( this.getCurrent() ) {
            evt.stop();
            this.pasteInTerminal(text);
            return;
        }

        const selection = this.editor.model.document.selection;
        const parent    = selection.getFirstPosition().parent;
        if( !selection.isCollapsed || !parent.is('element', 'paragraph') || !parent.isEmpty ) {
            return;
        }

        const promptLine = text.split('\n').find(line => !isPromptHeader(line)) ?? '';
        if( !startsWithSurePrompt(promptLine) || FORMATTED_HTML.test( data.dataTransfer.getData('text/html') ) ) {
            return;
        }

        evt.stop();
        this.editor.model.change(writer => {
            const terminal = writer.createElement('codeBlock', { language: TERMINAL_LANGUAGE });
            this.appendSession(writer, terminal, text);
            this.editor.model.insertContent(terminal, parent);
            writer.setSelection(terminal, 'end');
        });
    }

    pasteInTerminal(text) {
        const model     = this.editor.model;
        const selection = model.document.selection;

        model.change(writer => {

            const line      = this.getCurrentLine();
            const prompt    = promptLength(line.text);
            const isTyped   = selection.hasAttribute(TYPED);
            const [first, second = ''] = text.split('\n');

            // a new terminal already has its "$ ": a session that brings its own prompt takes its place
            const replacesPrompt =
                selection.isCollapsed && prompt > 0 && prompt === line.text.length &&
                promptLength(isPromptHeader(first) ? second : first) > 0;

            if( replacesPrompt ) {
                writer.remove( this.createRange(this.getCurrent(), line.start, line.start + prompt) );
            }

            const isLineEmpty = replacesPrompt || !line.text;
            const fragment = writer.createDocumentFragment();
            this.appendSession(writer, fragment, text, isLineEmpty ? undefined : (isTyped ? 0 : -1));

            writer.setSelection( model.insertContent(fragment).end );
        });
    }


    /**
     * The prompt is never typed, and nothing is left between it and the command ("sudo " written in front of one). Out of
     * a terminal, when its block becomes something else, the mark means nothing
     */
    fixTyped(writer) {
        const model = this.editor.model;
        const terminals = [];
        let isFixed = false;

        for( const root of model.document.getRoots() ) {
            for( const item of [...model.createRangeIn(root).getItems()] ) {

                if( isTerminal(item) ) {
                    terminals.push(item);

                } else if( item.is('$textProxy') && item.hasAttribute(TYPED) && !isTerminal(item.parent) ) {
                    writer.removeAttribute(TYPED, writer.createRangeOn(item));
                    isFixed = true;
                }
            }
        }

        for( const terminal of terminals ) {
            for( const line of this.getLines(terminal) ) {

                const prompt = promptLength(line.text);
                if( line.typedFrom < 0 || prompt === 0 ) {
                    continue;
                }

                if( line.typedFrom < prompt ) {
                    writer.removeAttribute(
                        TYPED, this.createRange(terminal, line.start + line.typedFrom, line.start + prompt)
                    );
                    isFixed = true;

                } else if( line.text.slice(prompt, line.typedFrom).trim() ) {
                    writer.setAttribute(
                        TYPED, true, this.createRange(terminal, line.start + prompt, line.start + line.typedFrom)
                    );
                    isFixed = true;
                }
            }
        }

        return isFixed;
    }


    /** Once "$ " is written at the start of a line, what follows is typed */
    typeAfterPrompt() {
        const model     = this.editor.model;
        const selection = model.document.selection;
        const terminal  = this.getCurrent();

        if( !terminal || !selection.isCollapsed || selection.hasAttribute(TYPED) ) {
            return;
        }

        const line      = this.getCurrentLine();
        const isAtEnd   = selection.getFirstPosition().offset === line.start + line.text.length;
        const isPrompt  = /\s$|^[A-Za-z]:\\.*>$/.test(line.text) && promptLength(line.text) === line.text.length;

        if( line.typedFrom >= 0 || !isAtEnd || !isPrompt ) {
            return;
        }

        // a bare # may start a comment, unless this terminal already uses it as its prompt
        if( hasRootPrompt(line.text) && line.start > 0 ) {

            const isRootSession =
                this.getLines(terminal).some(other => other.kind === 'command' && hasRootPrompt(other.text));

            if( !isRootSession ) {
                return;
            }
        }

        model.change(writer => writer.setSelectionAttribute(TYPED, true));
    }


    refreshView() {
        const model = this.editor.model;
        const wanted = new Map();
        let index = 0;

        for( const root of model.document.getRoots() ) {
            for( const item of model.createRangeIn(root).getItems() ) {

                if( !isTerminal(item) ) {
                    continue;
                }

                for( const line of this.getLines(item) ) {

                    index++;

                    if( ['command', 'continuation'].includes(line.kind) && line.text ) {
                        wanted.set(
                            'tliTerminalCommand:' + index,
                            this.createRange(item, line.start, line.start + line.text.length)
                        );
                    }

                    if( line.kind === 'command' && line.typedFrom > 0 ) {
                        wanted.set(
                            'tliTerminalPrompt:' + index,
                            this.createRange(item, line.start, line.start + line.typedFrom)
                        );
                    }
                }
            }
        }

        const current = new Map(
            [...model.markers]
                .filter(marker => /^tliTerminal(?:Command|Prompt):/.test(marker.name))
                .map(marker => [marker.name, marker.getRange()])
        );

        const isChanged =
            [...wanted].some(([name, range]) => !current.get(name)?.isEqual(range)) ||
            [...current.keys()].some(name => !wanted.has(name));

        // a change fires this method again: only when there is something to change
        if( isChanged ) {
            model.change(writer => {

                for( const name of current.keys() ) {
                    if( !wanted.has(name) ) {
                        writer.removeMarker(name);
                    }
                }

                for( const [name, range] of wanted ) {
                    if( !current.has(name) ) {
                        writer.addMarker(name, { range, usingOperation: false, affectsData: false });
                    } else if( !current.get(name).isEqual(range) ) {
                        writer.updateMarker(name, { range });
                    }
                }
            });
        }

        const terminal = this.getCurrent();
        if( terminal ) {
            this.summary = this.summarize( this.getLines(terminal) );
        }
    }

    summarize(lines) {
        const commands  = lines.filter(line => line.kind === 'command').length;
        const outputs   = lines.filter(line => ['output', 'answer'].includes(line.kind) && line.text.trim()).length;

        if( commands === 0 ) {
            return 'Nessun comando: indica quali righe si digitano';
        }

        return (
            commands + (commands === 1 ? ' comando, ' : ' comandi, ') +
            outputs + (outputs === 1 ? ' riga di output' : ' righe di output')
        );
    }
}


class TliTerminalCommand extends Command {
    refresh() {
        this.value      = !!this.editor.plugins.get('TliTerminalEditing').getCurrent();
        this.isEnabled  = this.editor.commands.get('codeBlock').isEnabled;
    }

    execute() {
        const editor    = this.editor;
        const model     = editor.model;
        const editing   = editor.plugins.get('TliTerminalEditing');

        if( editing.getCurrent() ) {
            editor.execute('codeBlock', { forceValue: false });
            return;
        }

        // commands written the old way, one ISTR paragraph each, become typed lines
        const blocks = [...model.document.selection.getSelectedBlocks()];
        const areAllCommands = blocks.every(block =>
            block.is('element', 'paragraph') && !block.isEmpty &&
            [...block.getChildren()].every(node => node.is('$text') && node.hasAttribute('code'))
        );

        model.change(writer => {

            if( areAllCommands ) {
                for( const block of blocks ) {
                    if( promptLength(block.getChild(0).data) === 0 ) {
                        writer.insertText('$ ', block, 0);
                    }
                }
            }

            editor.execute('codeBlock', { language: TERMINAL_LANGUAGE, forceValue: true });

            const terminal = editing.getCurrent();
            if( !terminal ) {
                return;
            }

            if( terminal.isEmpty ) {
                writer.insertText('$ ', terminal, 0);
                writer.setSelection(terminal, 'end');
                writer.setSelectionAttribute(TYPED, true);
                return;
            }

            const lines     = editing.getLines(terminal);
            const proposal  = proposeTyped( lines.map(line => line.text).join('\n') );
            lines.forEach((line, i) => {
                editing.markLine(writer, terminal, line, areAllCommands ? promptLength(line.text) : proposal[i]);
            });
        });
    }
}


/** "Riga digitata": typed or not. With a part of one line selected, it's about that part (an answer, an unknown prompt) */
class TliTerminalTypedCommand extends Command {
    refresh() {
        const editing = this.editor.plugins.get('TliTerminalEditing');
        this.isEnabled  = !!editing.getCurrent();
        this.value      = this.isEnabled && editing.getCurrentLine().typedFrom >= 0;
    }

    execute() {
        const model     = this.editor.model;
        const selection = model.document.selection;
        const editing   = this.editor.plugins.get('TliTerminalEditing');
        const terminal  = editing.getCurrent();
        const lines     = editing.getSelectedLines().filter(line => line.text.trim());

        if( lines.length === 0 ) {
            return;
        }

        const { start, end } = selection.getFirstRange();
        const isPartOfALine =
            !selection.isCollapsed && lines.length === 1 && lines[0].typedFrom < 0 && start.offset > lines[0].start;

        model.change(writer => {

            if( isPartOfALine ) {
                writer.setAttribute(TYPED, true, editing.createRange(terminal, start.offset, end.offset));
                return;
            }

            const areAllTyped = lines.every(line => line.typedFrom >= 0);

            for( const line of lines ) {

                if( areAllTyped ) {
                    writer.removeAttribute(
                        TYPED, editing.createRange(terminal, line.start, line.start + line.text.length)
                    );

                } else if( line.typedFrom < 0 ) {
                    const indentation = line.text.length - line.text.trimStart().length;
                    editing.markLine(writer, terminal, line, promptLength(line.text) || indentation);
                }
            }

            if( !selection.isCollapsed ) {
                return;
            }

            if( areAllTyped ) {
                writer.removeSelectionAttribute(TYPED);
            } else {
                writer.setSelectionAttribute(TYPED, true);
            }
        });
    }
}


/** "Sistema": the prompt in front of every command of the terminal */
class TliTerminalPromptCommand extends Command {
    refresh() {
        this.isEnabled = !!this.editor.plugins.get('TliTerminalEditing').getCurrent();
    }

    execute({ prompt }) {
        const editing   = this.editor.plugins.get('TliTerminalEditing');
        const terminal  = editing.getCurrent();
        const lines     = editing.getLines(terminal);

        this.editor.model.change(writer => {

            // from the last one: the offsets of the lines above stay right
            lines.forEach((line, i) => {

                if( line.kind !== 'command' ) {
                    return;
                }

                line.edits = [[line.start, line.typedFrom, prompt]];

                // Kali's prompt goes with both of its lines
                if( lines[i - 1]?.kind === 'header' ) {
                    line.edits.push([lines[i - 1].start, lines[i - 1].text.length + 1, '']);
                }
            });

            for( const [start, length, text] of lines.flatMap(line => line.edits ?? []).sort((a, b) => b[0] - a[0]) ) {

                if( length ) {
                    writer.remove( editing.createRange(terminal, start, start + length) );
                }

                if( text ) {
                    writer.insertText(text, terminal, start);
                }
            }
        });
    }
}


class TliTerminalUI extends Plugin {
    static get requires() { return [WidgetToolbarRepository]; }

    init() {
        const editor    = this.editor;
        const factory   = editor.ui.componentFactory;

        factory.add('tliTerminal', locale => {
            const view      = new ButtonView(locale);
            const command   = editor.commands.get('tliTerminal');

            view.set({
                label: 'Terminale',
                icon: $('#tli-toolbar-icons .bi-terminal')[0].outerHTML,
                tooltip: 'Terminale: i comandi con la risposta del PC',
                isToggleable: true
            });

            view.bind('isOn').to(command, 'value');
            view.bind('isEnabled').to(command, 'isEnabled');

            this.listenTo(view, 'execute', () => this.execute('tliTerminal'));

            return view;
        });

        factory.add('tliTerminalTyped', locale => {
            const view      = new ButtonView(locale);
            const command   = editor.commands.get('tliTerminalTyped');

            view.set({
                label: 'Riga digitata',
                withText: true,
                tooltip: 'La digita il lettore, oppure è la risposta del PC? Il testo non cambia (Ctrl+Invio)',
                isToggleable: true
            });

            view.bind('isOn').to(command, 'value');
            view.bind('isEnabled').to(command, 'isEnabled');

            this.listenTo(view, 'execute', () => this.execute('tliTerminalTyped'));

            return view;
        });

        factory.add('tliTerminalPrompt', locale => {
            const dropdownView  = createDropdown(locale);
            const choices       = new Collection();

            for( const [label, prompt] of Object.entries(PROMPTS) ) {
                choices.add({ type: 'button', model: new UIModel({ label, prompt, withText: true }) });
            }

            dropdownView.buttonView.set({
                label: 'Sistema',
                withText: true,
                tooltip: 'Il prompt davanti ai comandi'
            });

            dropdownView.bind('isEnabled').to(editor.commands.get('tliTerminalPrompt'), 'isEnabled');
            addListToDropdown(dropdownView, choices);

            this.listenTo(dropdownView, 'execute', evt => this.execute('tliTerminalPrompt', { prompt: evt.source.prompt }));

            return dropdownView;
        });

        factory.add('tliTerminalSummary', locale => {
            const view = new LabelView(locale);
            view.extendTemplate({ attributes: { class: ['tli-terminal-edit-summary'] } });
            view.bind('text').to(editor.plugins.get('TliTerminalEditing'), 'summary');
            return view;
        });
    }

    execute(command, options) {
        this.editor.execute(command, options);
        this.editor.editing.view.focus();
    }

    // the bar that appears only while the cursor is in a terminal
    afterInit() {
        this.editor.plugins.get(WidgetToolbarRepository).register('tliTerminal', {
            ariaLabel: 'Terminale',
            items: ['tliTerminalTyped', 'tliTerminalPrompt', '|', 'tliTerminalSummary'],
            getRelatedElement: selection => {

                if( !this.editor.commands.get('tliTerminal').value ) {
                    return null;
                }

                return selection.getFirstPosition()?.getAncestors().findLast(node => node.is('element', 'pre')) ?? null;
            }
        });
    }
}


/**
 * The yellow frame with two round buttons that an image has: a click on one starts a paragraph above or below the terminal,
 * which is otherwise left only with three Enters. CKEditor draws them on its widgets; a code block isn't one, so here are
 * its same classes, for its styles, with a click of our own.
 */
class TliTerminalTypeAround extends Plugin {
    static get requires() { return [TliTerminalEditing]; }

    init() {
        const editor        = this.editor;
        const editingView   = editor.editing.view;
        let currentPre      = null;

        // the editor converts a block again when its language changes: a terminal that becomes "Codice" loses all this
        editor.editing.downcastDispatcher.on('insert:codeBlock', (evt, data, { mapper, writer }) => {

            const pre = mapper.toViewElement(data.item)?.parent;
            if( !pre || !isTerminal(data.item) ) {
                return;
            }

            // at the start: after the <code>, CKEditor would take the end of the block for a position inside the <pre>
            writer.addClass('ck-widget', pre);
            writer.insert( writer.createPositionAt(pre, 0), this.createButtons(writer) );

        }, { priority: 'low' });

        // a phone has no pointer to hover with: the buttons are there also while the cursor is in the terminal
        editor.editing.downcastDispatcher.on('selection', (evt, data, { mapper, writer }) => {

            const terminal  = editor.plugins.get('TliTerminalEditing').getCurrent();
            const pre       = terminal ? mapper.toViewElement(terminal)?.parent : null;

            if( currentPre && currentPre !== pre ) {
                writer.removeClass('tli-terminal-edit-current', currentPre);
            }

            if( pre ) {
                writer.addClass('tli-terminal-edit-current', pre);
            }

            currentPre = pre;
        });

        // before CKEditor's own listener, which would look for a widget and find none
        editingView.addObserver(MouseObserver);
        this.listenTo(editingView.document, 'mousedown', (evt, data) => {

            const button    = data.domTarget.closest('.ck-widget__type-around__button');
            const pre       = button?.closest('pre');
            if( !pre ) {
                return;
            }

            evt.stop();
            data.preventDefault();

            const code = [...editingView.domConverter.mapDomToView(pre).getChildren()].find(node => node.is('element', 'code'));
            this.leave(
                editor.editing.mapper.toModelElement(code),
                button.classList.contains('ck-widget__type-around__button_before') ? 'before' : 'after'
            );

        }, { priority: 'high' });
    }


    createButtons(writer) {
        const t = this.editor.t;
        const titles = {
            before: t('Insert paragraph before block'),
            after:  t('Insert paragraph after block')
        };

        const attributes = { class: 'ck ck-reset_all ck-widget__type-around', contenteditable: 'false' };

        return writer.createUIElement('div', attributes, function(domDocument) {

            const wrapper = this.toDomElement(domDocument);

            for( const [position, title] of Object.entries(titles) ) {

                const button = domDocument.createElement('div');
                button.className    = 'ck ck-widget__type-around__button ck-widget__type-around__button_' + position;
                button.title        = title;
                button.innerHTML    = IconReturnArrow;
                button.setAttribute('aria-hidden', 'true');
                wrapper.append(button);
            }

            return wrapper;
        });
    }


    /** To the empty paragraph that is already there, or to a new one */
    leave(terminal, position) {
        const editor    = this.editor;
        const sibling   = position === 'before' ? terminal.previousSibling : terminal.nextSibling;

        if( sibling?.is('element', 'paragraph') && sibling.isEmpty ) {
            editor.model.change(writer => writer.setSelection(sibling, 0));
        } else {
            editor.execute('insertParagraph', { position: editor.model.createPositionAt(terminal, position) });
        }

        editor.editing.view.focus();
        editor.editing.view.scrollToTheSelection();
    }
}


export default class TliTerminalPlugin extends Plugin {
    static get requires() {
        return [TliTerminalEditing, TliTerminalUI, TliTerminalTypeAround];
    }
}
