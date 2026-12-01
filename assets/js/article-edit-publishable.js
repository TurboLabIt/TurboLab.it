//import $ from 'jquery';
import StatusBar from './article-edit-statusbar';
import ArticleMeta from "./article-edit-meta";
import ArticleAdvise from "./article-edit-advise";


// (admin) Bloccato/rimosso — mirrors App\Enum\PublishingStatus::KO
const PUBLISHING_STATUS_KO = 7;


const ArticlePublishable = {
    setPublishingStatus(status, onSuccessCallback) {
        setPublishingStatus(status, onSuccessCallback);
    },
    deleteArticle(onConfirmCallback) {
        deleteArticle(onConfirmCallback);
    }
};

export default ArticlePublishable;


$(document).on('click', '.tli-publishing-status-ready', (event) => {

    event.preventDefault();

    if( !confirm("Sei sicuro che l'articolo sia davvero pronto?") ) {
        return false;
    }

    // ✅ Pronto e finito (visibile al pubblico)
    setPublishingStatus(3);
})


// (admin) the publishing date of the meta strip, which comes again with the strip after every save: the date opens the
// picker, whose day, hour and minute go to the endpoint as one value. It saves on submit only, since the day changes at
// every digit typed (a year typed as 2027 goes through 0002, 0020, 0202), and "Salva" shows once the date changes
function publishedAtValue(form)
{
    return form.elements['date'].value + 'T' + form.elements['hour'].value + ':' + form.elements['minute'].value;
}


// back to the date as text, the picker as it was
function closePublishedAtPicker(form)
{
    form.reset();
    form.hidden = true;
    jQuery(form).find('[type="submit"]').prop('hidden', true);
    jQuery(form).closest('.tli-published-at').find('.tli-published-at-open').prop('hidden', false).trigger('focus');
}


$(document).on('click', '.tli-published-at-open', function() {

    this.hidden = true;
    jQuery(this).closest('.tli-published-at').find('form').prop('hidden', false).find('[name="date"]').trigger('focus');
});


$(document).on('input change', '.tli-published-at form', function() {

    jQuery(this).find('[type="submit"]').prop('hidden', publishedAtValue(this) === this.dataset.value);
});


// fills the picker with the current time, on the site's wall clock (Rome) whatever the browser's time zone: no save,
// "Salva" shows as for any change
$(document).on('click', '.tli-published-at-now', function() {

    let parts = {};
    new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Europe/Rome', year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
    }).formatToParts(new Date()).forEach(part => parts[part.type] = part.value);

    let form = this.form;
    form.elements['date'].value     = parts.year + '-' + parts.month + '-' + parts.day;
    form.elements['hour'].value     = parts.hour;
    form.elements['minute'].value   = parts.minute;
    jQuery(form).trigger('change');
});


$(document).on('click', '.tli-published-at-cancel', function() {

    closePublishedAtPicker(this.form);
});


$(document).on('keydown', '.tli-published-at form', function(event) {

    if( event.key === 'Escape' ) {
        closePublishedAtPicker(this);
    }
});


$(document).on('submit', '.tli-published-at form', function(event) {

    event.preventDefault();

    let publishedAt = publishedAtValue(this);
    if( publishedAt !== this.dataset.value ) {
        setPublishedAt( jQuery(this).attr('action'), publishedAt );
    }
});


// --------------- //

var articlePublishingRequest = null;
function setPublishingStatus(status, onSuccessCallback)
{
    StatusBar.setSaving();

    if( articlePublishingRequest != null ) {
        articlePublishingRequest.abort();
    }

    let article = jQuery('article');
    let endpoint= article.attr('data-set-publishing-status-url');
    let payload = {
        "status"    : status
    };

    articlePublishingRequest =
        jQuery.post(endpoint, payload, function(json) {

            StatusBar.setSaved(json.message);
            ArticleMeta.update(json);

            if( typeof onSuccessCallback === 'function' ) {
                onSuccessCallback();
            }

            // every status except "Bloccato/rimosso" implies content worth checking
            if( status != PUBLISHING_STATUS_KO ) {
                ArticleAdvise.runQuiet();
            }

        }, 'json')

            .fail(function(jqXHR, responseText) {
                StatusBar.setError(jqXHR, responseText);
            });
}


var articlePublishedAtRequest = null;
function setPublishedAt(endpoint, publishedAt)
{
    StatusBar.setSaving();

    if( articlePublishedAtRequest != null ) {
        articlePublishedAtRequest.abort();
    }

    articlePublishedAtRequest =
        jQuery.post(endpoint, {"publishedAt": publishedAt}, function(json) {

            StatusBar.setSaved(json.message);
            ArticleMeta.update(json);

        }, 'json')

            .fail(function(jqXHR, responseText) {
                StatusBar.setError(jqXHR, responseText);
            });
}


var articleDeleteRequest = null;
function deleteArticle(onConfirmCallback)
{
    let confirmMessage =
        "Eliminazione completa dell'articolo.\n\n" +
        "Questa operazione è IRREVERSIBILE: l'articolo verrà eliminato definitivamente e non potrà essere recuperato.\n\n" +
        "⚠️ Procedere?";

    if( !confirm(confirmMessage) ) {
        return false;
    }

    if( typeof onConfirmCallback === 'function' ) {
        onConfirmCallback();
    }

    let article     = jQuery('article');
    let endpoint    = article.attr('data-delete-url');

    if( !endpoint ) {
        return false;
    }

    StatusBar.setSaving();

    if( articleDeleteRequest != null ) {
        articleDeleteRequest.abort();
    }

    articleDeleteRequest =
        jQuery.post(endpoint, {}, function(json) {

            StatusBar.setSaved(json.message);

        }, 'json')

            .fail(function(jqXHR, responseText) {
                StatusBar.setError(jqXHR, responseText);
            })

            .always(function() {
                jQuery('body').addClass('tli-article-deleted');
            });
}
