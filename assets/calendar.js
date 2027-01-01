//import $ from 'jquery';
import './styles/calendar.css';

document.addEventListener('DOMContentLoaded', function() {
    var calendarEl = document.getElementById('calendar');

    // on the administrators' page only: they drag an article to another day to change its publishing date
    let setPublishedAtUrl = jQuery('#calendar').data('set-published-at-url');

    var calendar = new FullCalendar.Calendar(calendarEl, {
        // the months' and the days' names. The buttons' labels are in FullCalendar's file for the language, not loaded
        locale: 'it',
        buttonText: {today: 'Oggi'},
        buttonHints: {prev: 'Mese precedente', next: 'Mese successivo', today: 'Mese corrente'},
        firstDay: 1,
        initialView: 'dayGridMonth',
        // as tall as its events: by default it keeps its proportions, and scrolls inside
        height: 'auto',
        defaultTimedEventDuration: '00:01',
        validRange: {
            start: jQuery('#calendar').data('min-date'),
            // who can move the articles can also go past the last one
            end: setPublishedAtUrl ? null : jQuery('#calendar').data('max-date'),
        },
        events: {
            url: jQuery('#calendar').data('events-loading-url')
        },
        eventDidMount(info) {
            info.el.title = info.event.title;

            if( info.event.source?.id === 'videos' && info.event.url ) {
                info.el.target = '_blank';
            }
        },
        eventStartEditable: Boolean(setPublishedAtUrl),
        eventDrop(info) {
            setPublishedAt(calendar, setPublishedAtUrl.replace('{id}', info.event.id), info);
        }
    });
    calendar.render();

    // all the videos in one request, apart from the articles: those don't wait for YouTube, nor miss when it fails
    jQuery.getJSON(jQuery('#calendar').data('videos-loading-url'), function(videos) {
        addVideos(calendar, videos);
    });
});


// the videos of the YouTube channel, newest first. Nobody moves them from here: their date is YouTube's
function addVideos(calendar, videos)
{
    calendar.addEventSource({id: 'videos', events: videos, startEditable: false});

    // who can't go past the last article goes as far as the last scheduled video: the end is the day after it
    let validRange = calendar.getOption('validRange');
    if( !videos.length || !validRange.end ) {
        return;
    }

    let end = new Date(videos[0].start.slice(0, 10) + 'T00:00:00Z');
    end.setUTCDate(end.getUTCDate() + 1);
    end = end.toISOString().slice(0, 10);

    if( end > validRange.end ) {
        calendar.setOption('validRange', {start: validRange.start, end: end});
    }
}


// (admin) saves the day an article was dropped on, with the time it had. FullCalendar has already moved it
function setPublishedAt(calendar, endpoint, info)
{
    // the site's wall clock to the minute, as the events give it and the endpoint reads it: 2026-12-19T06:30
    let publishedAt         = info.event.startStr.slice(0, 16);
    let previousPublishedAt = info.oldEvent.startStr.slice(0, 16);

    // now in Rome, whatever the browser's time zone, written the same way: Swedish gives 2026-12-19 06:30
    let now = new Intl.DateTimeFormat('sv-SE', {timeZone: 'Europe/Rome', dateStyle: 'short', timeStyle: 'short'})
        .format(new Date()).replace(' ', 'T');

    // it asks when either date is past, the time included: rearranging what is still to come out is free
    let isPast          = date => date <= now;
    let describeDate    = date =>
        date.slice(0, 10).split('-').reverse().join('/') + ', ' + date.slice(11) + (isPast(date) ? ' (già passato)' : '');

    let confirmMessage =
        'Stai spostando "' + info.event.title + '"\n\n' +
        'dal ' + describeDate(previousPublishedAt) + '\n' +
        'al ' + describeDate(publishedAt) + '\n\n' +
        'Procedere?';

    if( (isPast(previousPublishedAt) || isPast(publishedAt)) && !confirm(confirmMessage) ) {
        info.revert();
        return;
    }

    // it stays where it is until the answer
    info.event.setProp('startEditable', false);

    jQuery.post(endpoint, {"publishedAt": publishedAt}, null, 'json')

        .fail(function(jqXHR) {
            info.revert();
            alert(jqXHR.responseText || "Impossibile spostare l'articolo: il server non risponde. Prova di nuovo");
        })

        // whatever the answer, the calendar shows what is stored
        .always(function() {
            calendar.refetchEvents();
        });
}
