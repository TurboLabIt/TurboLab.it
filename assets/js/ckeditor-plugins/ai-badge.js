import { Plugin, createDropdown, addListToDropdown, Collection, UIModel } from 'ckeditor5';
import StatusBar from '../article-edit-statusbar';
import ArticleMeta from '../article-edit-meta';
import { fitLongChoices } from '../article-edit-dropdown';


/**
 * "Uso AI": gives the article the AI badge (Badge::ID_AI) or takes it away. The button keeps its label; the menu checks
 * the stored choice, which the page gives in <article data-ai-badge>, and moves the check only once the server has
 * saved the new one. ArticleMeta.update() then shows or hides the badge above the text
 */
export default class TliAiBadgePlugin extends Plugin {
    init() {
        const editor = this.editor;

        editor.ui.componentFactory.add('tliAiBadge', locale => {

            const article = document.querySelector('article');
            const dropdownView = createDropdown(locale);

            // the choices are long: on a phone they wrap, and the panel opens where it fits on the screen
            fitLongChoices(dropdownView);

            dropdownView.buttonView.set({
                label: 'Uso AI',
                withText: true,
                tooltip: false
            });

            const choices = new Collection();

            for (const { value, label } of [
                { value: '1', label: 'Sì, uso sostanziale di AI per la produzione del testo' },
                { value: '0', label: 'No, nessuno/minimo uso di AI per la produzione del testo' }
            ]) {
                choices.add({
                    type: 'button',
                    model: new UIModel({
                        value,
                        label,
                        withText: true,
                        role: 'menuitemradio',
                        isOn: article.dataset.aiBadge === value
                    })
                });
            }

            addListToDropdown(dropdownView, choices, { ariaLabel: 'Uso AI', role: 'menu' });

            // the dropdown closes by itself on execute
            dropdownView.on('execute', evt => {

                const value = evt.source.value;

                StatusBar.setSaving();

                jQuery.post(article.dataset.setAiBadgeUrl, { aiBadge: value }, function (json) {

                    article.dataset.aiBadge = value;

                    for (const choice of choices) {
                        choice.model.isOn = choice.model.value === value;
                    }

                    StatusBar.setSaved(json.message);
                    ArticleMeta.update(json);

                }).fail(function (jqXHR, responseText) {

                    StatusBar.setError(jqXHR, responseText);
                });
            });

            return dropdownView;
        });
    }
}
