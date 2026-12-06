/**
 * The toolbar's menus whose choices are long ("Uso AI", "Stato di pubblicazione"): on a phone the choices wrap within
 * the panel (article-edit-ckeditor.css), and the panel opens on the side of its button where it fits on the screen.
 * CKEditor picks that side by measuring the window, which on a phone grows with anything that runs past the screen,
 * the panel being placed included (it is measured where it last opened): an overflowing side then seemed to fit.
 * The limiter is the screen as the page is laid out on it, which nothing widens (docs/assets-frontend.md)
 */
export function fitLongChoices(dropdownView) {

    dropdownView.class = 'tli-dropdown-long-labels';

    dropdownView.panelPositionLimiter = () => {
        const { clientWidth: width, clientHeight: height } = document.documentElement;
        return { top: 0, right: width, bottom: height, left: 0, width, height };
    };
}
