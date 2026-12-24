import { Plugin, MediaEmbed } from 'ckeditor5';

// a single video, in any form YouTube gives its address: watch?v=, youtu.be, shorts, live, embed. Not a playlist
const YOUTUBE_VIDEO_URL =
    /^(?:https?:)?(?:\/\/)?(?:(?:www|m|music)\.)?(?:youtu\.be\/|youtube(?:-nocookie)?\.com\/(?:watch\?(?:.*&)?v=|(?:embed|shorts|live|v)\/))([\w-]+)/i;

const embedUrl = videoId => `https://www.youtube-nocookie.com/embed/${videoId}?rel=0`;


// the "mediaEmbed" key of the editor's config: YouTube is the only provider, as on the server (HtmlProcessorForStorage)
export const YOUTUBE_MEDIA_EMBED = {
    providers: [{
        name: 'youtube',
        url: YOUTUBE_VIDEO_URL,
        // what the author sees while editing: the same player as the readers'
        html: ([, videoId]) =>
            `<iframe src="${embedUrl(videoId)}" style="display: block" allow="encrypted-media; picture-in-picture" allowfullscreen></iframe>`
    }]
};

// CKEditor's own texts say "media", but here it's always a YouTube video
export const YOUTUBE_TRANSLATIONS = {
    it: {
        dictionary: {
            'Media embed': 'Inserisci filmato YouTube',
            'Media URL': 'URL del filmato',
            'Paste the media URL in the input.': "Incolla qui l'URL del filmato da inserire",
            'Tip: Paste the URL into the content to embed faster.': "Puoi anche incollare l'URL direttamente nel testo",
            'This media URL is not supported.': "URL invalido! Incolla l'URL di un video YouTube",
            'media widget': 'filmato YouTube'
        }
    }
};


/**
 * YouTube videos, on top of CKEditor's MediaEmbed: the preview, the dialog and the embedding of a pasted URL are its own.
 * Here there is only what is ours: the markup of an article's video, and the button.
 */
export default class TliYoutube extends Plugin {
    static get pluginName() { return 'TliYoutube'; }

    static get requires() { return [MediaEmbed]; }

    init() {
        const editor = this.editor;

        // the page carries a plain <iframe> (HtmlProcessorForDisplay): MediaEmbed doesn't know it
        editor.conversion.for('upcast').elementToElement({
            view: { name: 'iframe', attributes: { src: YOUTUBE_VIDEO_URL } },
            model: (viewIframe, { writer }) => writer.createElement('media', { url: viewIframe.getAttribute('src') })
        });

        // and it's saved as one, in a paragraph of its own. Not as MediaEmbed's <figure>: the server doesn't allow the tag, and
        // without it two videos in a row would end up in the same paragraph, where their placeholders are no longer recognized
        editor.conversion.for('dataDowncast').elementToStructure({
            model: { name: 'media', attributes: ['url'] },
            view: (media, { writer }) => {
                const [, videoId] = media.getAttribute('url').match(YOUTUBE_VIDEO_URL);
                return writer.createContainerElement('p', null, [
                    writer.createEmptyElement('iframe', { src: embedUrl(videoId) })
                ]);
            },
            converterPriority: 'high'
        });

        // MediaEmbed's button, with our icon
        editor.ui.componentFactory.add('tliyoutube', () => {
            const view = editor.ui.componentFactory.create('mediaEmbed');
            view.set({
                icon: $('#tli-toolbar-icons .bi-youtube')[0].outerHTML,
                label: 'Inserisci filmato YouTube'
            });

            return view;
        });
    }
}
