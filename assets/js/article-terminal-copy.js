/** The button next to each command of a terminal (TerminalRenderer.php) copies the command, without its prompt */
$(document).on('click', '.tli-terminal-copy', async function () {

    const $button = $(this);

    try {
        await navigator.clipboard.writeText( $button.siblings('kbd').text() );
    } catch {
        return;
    }

    $button.addClass('tli-terminal-copied');
    setTimeout(() => $button.removeClass('tli-terminal-copied'), 1200);
});
