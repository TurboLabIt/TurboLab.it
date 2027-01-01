// the LED border of the button above the article's text: one lap, when the reader gets to see the whole button
const googleFavorites = document.getElementById('tli-google-favorites');

if(googleFavorites) {

    new IntersectionObserver(function(entries, observer) {

        // not 1: a position in fractions of a pixel may never get there
        if( !entries.some(entry => entry.intersectionRatio >= 0.95) ) return;

        observer.disconnect();
        googleFavorites.classList.add('tli-led-on');

    // not at the very bottom of the screen: whoever scrolls would miss it
    }, {threshold: 0.95, rootMargin: '0px 0px -10% 0px'}).observe(googleFavorites);
}
