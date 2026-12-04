<?php
namespace App\Tests\Smoke;

use App\Exception\AjaxOnlyException;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;


/**
 * The level the ErrorListener logs an uncaught exception at, with framework.exceptions (config/packages/framework.yaml):
 * since Symfony 8.2 a 4xx is a warning, below the action_level of prod's fingers_crossed handler, so prod.log lost
 * them. AjaxOnlyException can't be reached through HTTP here (ajaxOnly() does nothing in the test env), hence the
 * listener itself, as the container builds it
 */
class HttpErrorLogLevelTest extends BaseT
{
    public static function exceptionProvider() : array
    {
        return [
            '400'                   => [new BadRequestHttpException(), LogLevel::ERROR],
            '401 from the firewall' => [new HttpException(401), LogLevel::ERROR],
            '403'                   => [new AccessDeniedHttpException(), LogLevel::ERROR],
            '409'                   => [new ConflictHttpException(), LogLevel::ERROR],
            '422'                   => [new UnprocessableEntityHttpException(), LogLevel::ERROR],
            '429'                   => [new TooManyRequestsHttpException(), LogLevel::ERROR],
            // a bot calling an AJAX endpoint: the mapping lists it first, or HttpException's entry would win over
            // its own #[WithLogLevel]
            'AjaxOnlyException'     => [new AjaxOnlyException(), LogLevel::INFO],
            // untouched: Symfony's own level for an exception that isn't a 4xx
            'not an HTTP exception' => [new RuntimeException(), LogLevel::CRITICAL]
        ];
    }


    #[DataProvider('exceptionProvider')]
    public function testUncaughtExceptionLogLevel(Throwable $exception, string $expectedLevel) : void
    {
        $listener = static::getService('exception_listener');
        $this->assertNotNull($listener);

        $level = new ReflectionMethod($listener, 'resolveLogLevel')->invoke($listener, $exception);
        $this->assertSame($expectedLevel, $level);
    }
}
