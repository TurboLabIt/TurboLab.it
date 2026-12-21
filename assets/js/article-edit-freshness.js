/**
 * The open editor notices an edit made elsewhere (another tab, a co-author, a script, straight in the database): it asks
 * the server for the revision of the stored text every few seconds, and as soon as the author comes back to the page. A
 * page with nothing to save then reloads by itself; one with unsaved changes says so in the status bar.
 *
 * Usage
 * =====
 * import ArticleFreshness from './article-edit-freshness';
 * ArticleFreshness.start(editor);
 */

import ArticleContentEditable from './article-edit-contenteditable';

const CHECK_EVERY_MS = 20 * 1000;

const ArticleFreshness = {
    start(editor) {
        startChecking(editor);
    }
};

export default ArticleFreshness;

// --------------- //

let checkInProgress = false;

// logged out, article deleted...: asking again makes sense only when the author comes back to the page
let refused = false;


function startChecking(editor)
{
    const check = () => checkStoredRevision(editor);

    setInterval(() => {
        if( !refused ) {
            check();
        }
    }, CHECK_EVERY_MS);

    window.addEventListener('focus', check);
    document.addEventListener('visibilitychange', check);
}


function checkStoredRevision(editor)
{
    if( document.hidden || checkInProgress || ArticleContentEditable.isSaving() ) {
        return;
    }

    checkInProgress = true;
    const pageRevision = ArticleContentEditable.getRevision();

    jQuery.ajax({
        url: jQuery('article').attr('data-revision-url'),
        dataType: 'json',
        timeout: CHECK_EVERY_MS,
        // not counted in jQuery.active, which isBusy() reads
        global: false
    })
        .always(function() {
            checkInProgress = false;
        })

        .done(function(json) {

            refused = false;

            // an answer older than a save says nothing: the next check will tell
            const savedMeanwhile = ArticleContentEditable.isSaving() || ArticleContentEditable.getRevision() !== pageRevision;

            if( !savedMeanwhile && !isBusy(editor) ) {
                ArticleContentEditable.compareWithStored(json.revision);
            }
        })

        .fail(function(jqXHR) {
            refused = jqXHR.status >= 400 && jqXHR.status < 500;
        });
}


// what a reload would interrupt, besides the text: the next check tries again
function isBusy(editor)
{
    return (
        // an upload, a change of tags or status...
        jQuery.active > 0 ||
        jQuery('.modal.show').length > 0 ||
        // the publishing date, the address of a link... The title is part of the text
        jQuery(document.activeElement).is('input, select, textarea:not([data-tli-editable-id="title"])') ||
        editor.editing.view.document.isComposing
    );
}
