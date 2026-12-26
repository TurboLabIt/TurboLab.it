import { Plugin, CodeBlock } from 'ckeditor5';
import { TERMINAL_LANGUAGE } from './terminal';

/**
 * "Codice" button: the built-in CodeBlock dropdown (<pre><code>), re-skinned. The main part
 * inserts/toggles a block repeating the last language chosen (default: "Testo semplice", no
 * class, no highlighting); the arrow opens the language list built in article-edit-ckeditor.js
 * from the server-provided allowlist.
 *
 * A terminal is a code block too, but it has a button of its own (terminal.js): here its language isn't offered, and
 * isn't the one the main part repeats.
 */
export default class TliCodicePlugin extends Plugin {
    static get requires() {
        return [CodeBlock];
    }

    init() {
        const editor    = this.editor;
        const command   = editor.commands.get('codeBlock');
        const languages = editor.config.get('codeBlock.languages').map(definition => definition.language);
        let lastLanguage = languages[0];

        this.listenTo(command, 'execute', (evt, args) => {

            const options = args[0] ?? {};

            if( options.usePreviousLanguageChoice ) {
                args[0] = { language: lastLanguage, forceValue: !command.value || command.value === TERMINAL_LANGUAGE };
            } else if( options.language && options.language !== TERMINAL_LANGUAGE ) {
                lastLanguage = options.language;
            }

        }, { priority: 'high' });

        editor.ui.componentFactory.add('tliCodice', () => {

            const dropdownView = editor.ui.componentFactory.create('codeBlock');

            dropdownView.buttonView.set({
                label: 'Codice',
                icon: $('#tli-toolbar-icons .bi-code-square')[0].outerHTML,
                tooltip: 'Codice: il contenuto di un file, uno script'
            });

            dropdownView.buttonView.unbind('isOn');
            dropdownView.buttonView.bind('isOn').to(command, 'value', value => !!value && value !== TERMINAL_LANGUAGE);

            // CKEditor builds the list the first time it opens, one item per language, in the same order
            dropdownView.once('change:isOpen', () => {
                const item = dropdownView.listView.items.get( languages.indexOf(TERMINAL_LANGUAGE) );
                if( item ) {
                    item.isVisible = false;
                }
            });

            return dropdownView;
        });
    }
}
