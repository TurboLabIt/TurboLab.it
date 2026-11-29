<?php
namespace App\Exception;

use Psr\Log\LogLevel;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;


// bot/crawler hits on AJAX-only endpoints are expected, not bugs.
// Log at info so prod's fingers_crossed handler (action_level: error) never flushes it to prod.log.
#[WithLogLevel(LogLevel::INFO)]
class AjaxOnlyException extends BadRequestHttpException
{
    public function __construct(string $message = 'This page can only be requested via AJAX', ?Throwable $previous = null, int $code = 0, array $headers = [])
    {
        parent::__construct($message, $previous, $code, $headers);
    }
}
