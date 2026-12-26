import { Plugin, CodeBlock, MouseObserver, IconReturnArrow } from 'ckeditor5';

const CURRENT_CLASS = 'tli-code-block-current';

/**
 * The way out of a code block, "Codice" or "Terminale": the yellow frame with two round buttons that an image has. A click
 * on one starts a paragraph above or below the block, which is otherwise left only with three Enters. CKEditor draws them on
 * its widgets; a code block isn't one, so here are its same classes, for its styles, with a click of our own.
 */
export default class TliCodeBlockExit extends Plugin {
    static get requires() { return [CodeBlock]; }

    init() {
        const editor        = this.editor;
        const editingView   = editor.editing.view;
        let currentPre      = null;

        editor.editing.downcastDispatcher.on('insert:codeBlock', (evt, data, { mapper, writer }) => {

            const pre = mapper.toViewElement(data.item)?.parent;
            if( !pre ) {
                return;
            }

            // at the start: after the <code>, CKEditor would take the end of the block for a position inside the <pre>
            writer.addClass('ck-widget', pre);
            writer.insert( writer.createPositionAt(pre, 0), this.createButtons(writer) );

        }, { priority: 'low' });

        // a phone has no pointer to hover with: the buttons are there also while the cursor is in the block
        editor.editing.downcastDispatcher.on('selection', (evt, data, { mapper, writer }) => {

            const block = data.selection.getFirstPosition()?.findAncestor('codeBlock');
            const pre   = block ? mapper.toViewElement(block)?.parent : null;

            if( currentPre && currentPre !== pre ) {
                writer.removeClass(CURRENT_CLASS, currentPre);
            }

            if( pre ) {
                writer.addClass(CURRENT_CLASS, pre);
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
    leave(block, position) {
        const editor    = this.editor;
        const sibling   = position === 'before' ? block.previousSibling : block.nextSibling;

        if( sibling?.is('element', 'paragraph') && sibling.isEmpty ) {
            editor.model.change(writer => writer.setSelection(sibling, 0));
        } else {
            editor.execute('insertParagraph', { position: editor.model.createPositionAt(block, position) });
        }

        editor.editing.view.focus();
        editor.editing.view.scrollToTheSelection();
    }
}
