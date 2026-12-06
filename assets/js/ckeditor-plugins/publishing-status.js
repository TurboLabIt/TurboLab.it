import { Plugin, createDropdown, ButtonView } from 'ckeditor5';
import ArticlePublishable from '../article-edit-publishable';
import { fitLongChoices } from '../article-edit-dropdown';


export default class TliPublishingStatus extends Plugin {
    init() {
        const editor = this.editor;

        editor.ui.componentFactory.add('tliPublishingStatus', locale => {

            const dropdownView = createDropdown(locale);

            // the choices are long: on a phone they wrap, and the panel opens where it fits on the screen
            fitLongChoices(dropdownView);

            // Initial button label
            dropdownView.buttonView.set({
                label: 'Stato di pubblicazione',
                withText: true,
                tooltip: true
            });

            const choices = [
                { value: 0, label: '🚧 Bozza in lavorazione (nascosto al pubblico)' },
                { value: 3, label: '✅ Pronto e finito (visibile al pubblico)' },
                { value: 5, label: '(admin) Pubblicato rispettando pianificazione' },
                { value: 55, label: '(admin) Pubblicato urgentemente (scavalca altri articoli)' },
                { value: 7, label: '(admin) Bloccato/rimosso' }
            ];

            // Build the panel with plain ButtonViews (no Model/Collection needed)
            for(const { value, label } of choices) {

                if( !TLI_EDITOR_AVAILABLE_PUBLISHING_STATUSES.includes(value) ) {
                    continue;
                }

                const itemBtn = new ButtonView(locale);
                itemBtn.set({
                    label,
                    withText: true
                });

                itemBtn.on('execute', () => {

                    ArticlePublishable.setPublishingStatus(value, function() {
                        dropdownView.buttonView.set({ label });
                    });

                    dropdownView.isOpen = false;
                });

                dropdownView.panelView.children.add(itemBtn);
            }

            if( jQuery('article').attr('data-delete-url') ) {

                const deleteLabel = '(admin) ❌ Eliminazione completa';

                const deleteBtn = new ButtonView(locale);
                deleteBtn.set({
                    label: deleteLabel,
                    withText: true
                });

                deleteBtn.on('execute', () => {

                    ArticlePublishable.deleteArticle(function() {
                        dropdownView.buttonView.set({ label: deleteLabel });
                    });

                    dropdownView.isOpen = false;
                });

                dropdownView.panelView.children.add(deleteBtn);
            }

            return dropdownView;
        });
    }
}
