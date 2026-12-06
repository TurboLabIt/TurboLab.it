<?php
define('TLI_SITE_URL', 'https://' . $_SERVER["SERVER_NAME"]);

header('Content-Type: text/plain; charset=utf-8');

// no search engine should list them: login, logout and comments are under /ajax/, the rest are the app's own calls
header('X-Robots-Tag: noindex');

set_exception_handler(function(Throwable $exception) {

    if( method_exists($exception, 'getStatusCode') ) {

        http_response_code($exception->getStatusCode());

    } else {

        http_response_code(500);
    }

    die( $exception->getMessage() );
});


set_error_handler(function (int $severity, string $message, string $file, int $line) {

    // don't promote deprecations/notices to exceptions: third-party libs (phpBB core on
    // PHP 8.4+) emit them and we can't patch upstream. let PHP's default handler log them.
    if( $severity & (E_DEPRECATED | E_USER_DEPRECATED | E_NOTICE | E_USER_NOTICE) ) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

/**
 * Fatal Error Catcher (Shutdown Function)
 *
 * This function is registered to run at the end of the script's execution.
 * Its primary purpose here is to catch fatal errors (like E_ERROR) that
 * cannot be handled by the custom error handler.
 */
register_shutdown_function(function() {

    $error = error_get_last();

    // Check if a fatal error occurred.
    if ($error !== null && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {

        if (!headers_sent()) {
            http_response_code(500);
        }

        echo $error['message'];
    }
});


// HTML response
function tliHtmlResponse(string $message, int $httpStatusCode) : never
{
    http_response_code($httpStatusCode);
    die($message);
}


// the REAL TCP peer that opened the connection, from nginx's real_ip module
// ($realip_remote_addr), passed through as TLI_REAL_REMOTE_ADDR. Unlike $_SERVER['REMOTE_ADDR'], this is
// NEVER rewritten from a client-supplied X-Forwarded-For, so it can't be spoofed by a request header.
function tliRealClientIp() : ?string
{
    return $_SERVER['TLI_REAL_REMOTE_ADDR'] ?? null;
}


function tliAssertLoopbackOnly() : void
{
    if( tliRealClientIp() !== '127.0.0.1' ) {
        tliHtmlResponse('This page is for internal use only', 403);
    }
}


if( !defined('THIS_SPECIAL_PAGE_PATH') ) {
    tliHtmlResponse('Special page path is undefined', 500);
}

$requestUri = $_SERVER["REQUEST_URI"] ?? '';
if( !str_starts_with($requestUri, THIS_SPECIAL_PAGE_PATH) ) {
    tliHtmlResponse("L'URL di questa pagina è " . TLI_SITE_URL . THIS_SPECIAL_PAGE_PATH, 400);
}

$txtPleaseReport = '🪲 Per favore, <a href="/forum/posting.php?mode=post&f=6">segnalaci subito il problema</a>, grazie!';

require TLI_PROJECT_DIR . 'src/Entity/BaseEntity.php';
require TLI_PROJECT_DIR . 'src/Entity/PhpBB/Forum.php';
require TLI_PROJECT_DIR . 'src/Service/HtmlProcessorBase.php';
require TLI_PROJECT_DIR . 'src/Twig/TliRuntime.php';
