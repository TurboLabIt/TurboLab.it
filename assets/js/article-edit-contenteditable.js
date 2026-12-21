//import $ from 'jquery';
import { fastHash16ElementHtml } from './hashing';
import debounce from './debouncer';
import StatusBar from './article-edit-statusbar';
import ArticleMeta from "./article-edit-meta";


const ArticleContentEditable = {
    // CKEditor is ready: from here on the page knows what is saved and what isn't
    start(editor) {
        start(editor);
    },
    save(title, body, token) {
        saveArticle(title, body, token);
    },
    showWarningIfChanged() {
        showWarningIfChanged();
    },
    hasUnsavedChanges() {
        return detectUnsavedChanges();
    },
    isSaving() {
        return saveInProgress;
    },
    getRevision() {
        return revision;
    },
    // what the server says is stored now (article-edit-freshness.js)
    compareWithStored(storedRevision) {
        compareWithStored(storedRevision);
    }
};

export default ArticleContentEditable;

// --------------- //

const TITLE_FIELD       = $('[data-tli-editable-id="title"]');
const SAVE_TIMEOUT_MS   = 60 * 1000;
// for this tab, across the reload: the stored revision the page reloaded for
const RELOADED_FOR_KEY  = 'tli-article-reloaded-for';

let bodyEditor = null;

// the text as last saved: the one the page was loaded with, then the one the last successful save sent
let savedTextHash = null;

// Article::getContentRevision() of the stored text this page started from. Each save sends it, and the server refuses one
// that would wipe out an edit made elsewhere in the meantime
let revision = $('article').attr('data-revision');

// the stored text is no longer the one this page started from, and the page has unsaved changes
let changedElsewhere = false;

// a reload that didn't bring the stored text it was for: not to be tried again, or the page would reload forever
let reloadedInVainFor = null;

let saveInProgress = false;
let queuedSave = null;


function start(editor)
{
    bodyEditor = editor;

    // defaultValue: the title may have been edited already, while CKEditor was loading
    savedTextHash = hashText(TITLE_FIELD[0].defaultValue, editor.getData());
    showWarningIfChanged();

    const reloadedFor = sessionStorage.getItem(RELOADED_FOR_KEY);
    if( reloadedFor === null ) {
        return;
    }

    sessionStorage.removeItem(RELOADED_FOR_KEY);
    reloadedInVainFor = reloadedFor === revision ? null : reloadedFor;

    if( !detectUnsavedChanges() ) {
        StatusBar.setInfo('🔄 Articolo ricaricato: era stato modificato altrove');
    }
}


function hashText(title, body)
{
    return fastHash16ElementHtml(title) + '|' + fastHash16ElementHtml(body);
}


// on the editor's data, not on its HTML: there a click on a link or an image adds a class, and would pass for a change
function detectUnsavedChanges()
{
    return bodyEditor === null || saveInProgress || hashText(TITLE_FIELD.val(), bodyEditor.getData()) !== savedTextHash;
}


function showWarningIfChanged()
{
    // the end of the save shows what's left to save
    if( saveInProgress ) {
        return;
    }

    if( !detectUnsavedChanges() ) {

        StatusBar.hideWarning();

    } else if( changedElsewhere ) {

        StatusBar.setChangedElsewhere();

    } else {

        StatusBar.setUnsaved();
    }
}


function compareWithStored(storedRevision)
{
    if( storedRevision === revision ) {

        // the edit made elsewhere is gone
        if( changedElsewhere ) {
            changedElsewhere = false;
            showWarningIfChanged();
        }

        return;
    }

    if( detectUnsavedChanges() ) {

        changedElsewhere = true;
        StatusBar.setChangedElsewhere();

    } else if( storedRevision !== reloadedInVainFor ) {

        reloadArticle(storedRevision);
    }
}


function reloadArticle(storedRevision)
{
    sessionStorage.setItem(RELOADED_FOR_KEY, storedRevision);
    location.reload();
}


// remove <new-line> and double spaces from the title field; returns true if something was cleaned
function cleanTitleField()
{
    let titleField = TITLE_FIELD[0];
    if( !titleField ) {
        return false;
    }

    const cleaned = titleField.value.replace(/\s+/g, ' ');
    if( titleField.value === cleaned ) {
        return false;
    }

    titleField.value = cleaned;
    // auto-height recalc since the value may have shrunk
    titleField.style.height = "auto";
    titleField.style.height = titleField.scrollHeight + "px";
    return true;
}


// title auto-sizing
TITLE_FIELD.css({

    height: TITLE_FIELD[0].scrollHeight + "px",
    overflowY: "hidden"
});

$(document).on('input', '[data-tli-editable-id="title"]', function() {

    // auto-height
    this.style.height = "auto";
    this.style.height = this.scrollHeight + "px";

});


$(document).on('blur', '[data-tli-editable-id="title"]', function() {

    if( cleanTitleField() ) {
        // refresh the unsaved-warning state in case the cleaned value now matches the saved hash
        showWarningIfChanged();
    }
});


$(document).on('input', '[data-tli-editable-id="title"]', debounce(function() {
    showWarningIfChanged();
}, 350));


function saveArticle(title, body, token, overwrite)
{
    // Block saves while pasted images are still being uploaded, otherwise the body
    // would be persisted with huge "data:image/...;base64,..." payloads.
    if( typeof window.TLI_PENDING_IMAGE_UPLOADS === 'function' && window.TLI_PENDING_IMAGE_UPLOADS() > 0 ) {
        StatusBar.setError(
            { responseText: 'Caricamento immagini in corso, attendi qualche istante e riprova.' },
            'error'
        );
        return;
    }

    // one save at a time, the last one asked for goes next. Aborting the running one wouldn't stop the server from storing
    // it, and the revision sent by the next would then be the old one, refused as if someone else had edited the article
    if( saveInProgress ) {
        queuedSave = [title, body, token, overwrite];
        return;
    }

    // clean the title in case the user hit Ctrl+S without blurring the field first
    cleanTitleField();

    StatusBar.setSaving();

    let payload = {
        "title" : title ?? TITLE_FIELD.val(),
        "body"  : body ?? bodyEditor.getData(),
        "token" : token ?? null
    };

    // without it, the server saves whatever is stored now
    if( !overwrite ) {
        payload.revision = revision;
    }

    saveInProgress = true;

    $.ajax({
        url: $('article').attr('data-save-url'),
        type: 'POST',
        data: payload,
        dataType: 'json',
        timeout: SAVE_TIMEOUT_MS
    })
        .always(function() {
            saveInProgress = false;
        })

        .done(function(json) {

            revision            = json.revision;
            savedTextHash       = hashText(payload.title, payload.body);
            changedElsewhere    = false;
            reloadedInVainFor   = null;

            StatusBar.setSaved(json.message);
            ArticleMeta.update(json);

            // something was typed while it was being saved
            if( detectUnsavedChanges() ) {
                StatusBar.setUnsaved();
            }
        })

        .fail(function(jqXHR, responseText) {

            // 412: the article was modified elsewhere, nothing was saved
            if( jqXHR.status !== 412 ) {

                StatusBar
                    .setError(jqXHR, responseText)
                    .showTrySaveAgain();

            } else if( detectUnsavedChanges() ) {

                changedElsewhere = true;
                StatusBar.setChangedElsewhere();

            } else {

                reloadArticle('');
            }
        })

        .always(function() {

            if( queuedSave !== null ) {

                const nextSave = queuedSave;
                queuedSave = null;
                saveArticle(...nextSave);
            }
        });
}


$(document).on('click', '.tli-warning-unsaved,.tli-action-try-again',  function(event) {

    event.preventDefault();
    $('#tli-ckeditor-save').trigger('click');
});


$(document).on('click', '.tli-reload-article', function() {
    reloadArticle('');
});


$(document).on('click', '.tli-overwrite-article', function() {
    saveArticle(null, null, null, true);
});


$(document).on('keydown', function(event) {

    // CTRL+S or Command+S (Mac)
    if( (event.ctrlKey || event.metaKey) && (event.key === 's' || event.key === 'S') ) {

        event.preventDefault();
        $('#tli-ckeditor-save').first().trigger('click');
        return false;
    }

    // CTRL+1 or Command+1 (Mac)
    if( (event.ctrlKey || event.metaKey) && event.key === '1' ) {

        event.preventDefault();
        $('[data-cke-tooltip-text="Titolo (Ctrl+1)"]').first().trigger('click');
        return false;
    }

    // CTRL+M or Command+M (Mac)
    if( (event.ctrlKey || event.metaKey) && (event.key === 'm' || event.key === 'M') ) {

        event.preventDefault();
        $('[data-cke-tooltip-text="Istruzioni (Ctrl+M)"]').first().trigger('click');
        return false;
    }

    // CTRL+K or Command+K (Mac) — Link article
    if( (event.ctrlKey || event.metaKey) && (event.key === 'l' || event.key === 'L') ) {

        event.preventDefault();
        $('[data-cke-tooltip-text="Inserisci link ad articolo (Ctrl+L)"]').first().trigger('click');
        return false;
    }

    // CTRL+D or Command+D (Mac) — Link file (overrides browser bookmark shortcut)
    if( (event.ctrlKey || event.metaKey) && (event.key === 'd' || event.key === 'D') ) {

        event.preventDefault();
        $('[data-cke-tooltip-text="Aggiungi un Download (Ctrl+D)"]').first().trigger('click');
        return false;
    }

    return true;
});
