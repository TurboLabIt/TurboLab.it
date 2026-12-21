/**
 * Usage
 * =====
 * import StatusBar from './article-edit-statusbar';
 * StatusBar.show();
 */

const articleSavingStatusBar = jQuery('#tli-article-saving-status-bar');

const StatusBar = {
    setUnsaved() {
        this.show();
        setArticleSavingStatusBar('alert-danger', 1, 0, 0);
        return this;
    },
    setSaving() {
        this.show();
        setArticleSavingStatusBar('alert-primary', 0, 1, 0);
        return this;
    },
    setSaved(responseText) {
        this.show();
        setArticleSavingStatusBar('alert-success', 0, 0, responseText);
        return this;
    },
    setInfo(text) {
        this.show();
        setArticleSavingStatusBar('alert-primary', 0, 0, text);
        return this;
    },
    // the article was modified elsewhere while this page has unsaved changes: reload or overwrite
    setChangedElsewhere() {
        this.show();
        setArticleSavingStatusBar('alert-warning', 0, 0, 0);
        articleSavingStatusBar.find('.tli-changed-elsewhere').removeClass('collapse');
        return this;
    },
    setError(jqXHR, responseText) {
        if(responseText != 'abort') {
            this.show();
            // no text at all when the server can't be reached or takes too long
            setArticleSavingStatusBar('alert-danger', 0, 0, jqXHR.responseText || 'Il server non ha risposto: riprova tra poco.');
        }
        return this;
    },
    showTrySaveAgain() {
        this.show();
        articleSavingStatusBar.find('.tli-action-try-again').removeClass('collapse');
        return this;
    },
    show() {
        articleSavingStatusBar.removeClass('collapse');
        return this;
    },
    hide() {
        articleSavingStatusBar.addClass('collapse');
        return this;
    },
    // only a warning that no longer holds: "saved" and the errors stay
    hideWarning() {
        if( articleSavingStatusBar.find('.tli-warning-unsaved, .tli-changed-elsewhere').not('.collapse').length > 0 ) {
            this.hide();
        }
        return this;
    }
};

export default StatusBar;


function setArticleSavingStatusBar(alertClass, showUnsavedTextMessage, showLoaderino, responseText)
{
    let articleSavingStatusBar = jQuery('#tli-article-saving-status-bar');
    articleSavingStatusBar.find('.tli-action-try-again, .tli-changed-elsewhere').addClass('collapse');

    let alertContainer = articleSavingStatusBar.find('.alert');
    alertContainer
        .removeClass('alert-primary alert-success alert-danger alert-warning')
        .addClass(alertClass);

    let textContainer = articleSavingStatusBar.find('.tli-warning-unsaved');
    showUnsavedTextMessage ? textContainer.removeClass('collapse') : textContainer.addClass('collapse');

    let loaderino = articleSavingStatusBar.find('.tli-loaderino');
    showLoaderino ? loaderino.removeClass('collapse') : loaderino.addClass('collapse');

    let responseTarget = articleSavingStatusBar.find('.tli-response-target');

    if( responseText === 0 ) {

        responseTarget.addClass('collapse');

    } else {

        responseTarget
            .removeClass('collapse')
            .html(responseText);
    }
}
