<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\App;
use App\Core\Logger;

/** Central place that turns any error into the JSON envelope. Production never shows details. */
final class ErrorHandler
{
    private static bool $debug = false;

    public static function register(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
            if (!(error_reporting() & $no)) {
                return false;
            }
            Logger::warning('PHP notice/warning: ' . $msg, ['file' => basename($file), 'line' => $line]);
            return true;
        });
        set_exception_handler([self::class, 'handle']);
        register_shutdown_function(static function (): void {
            $e = error_get_last();
            if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                Logger::error('Fatal error: ' . $e['message'], ['file' => basename($e['file']), 'line' => $e['line']]);
                if (!headers_sent()) {
                    self::respond(Response::error(500, 'server_error', self::GENERIC, [], ['request_id' => App::requestId()]));
                }
            }
        });
    }

    public static function setDebug(bool $debug): void
    {
        self::$debug = $debug;
    }

    private const GENERIC = 'Something went wrong on our side. Please try again. If it keeps happening, give support this request ID.';

    public static function handle(\Throwable $e): void
    {
        self::respond(self::toResponse($e));
    }

    public static function toResponse(\Throwable $e): Response
    {
        if ($e instanceof ApiException) {
            $r = Response::error($e->status, $e->errorCode, $e->getMessage(), $e->fields);
            $r->headers = $e->headers;
            return $r;
        }
        Logger::error('Unhandled ' . $e::class . ': ' . $e->getMessage(), [
            'file' => basename($e->getFile()),
            'line' => $e->getLine(),
            'trace' => substr($e->getTraceAsString(), 0, 3000),
        ]);
        $extra = ['request_id' => App::requestId()];
        if (self::$debug) {
            $extra['detail'] = $e::class . ': ' . $e->getMessage(); // development only
        }
        return Response::error(500, 'server_error', self::GENERIC, [], $extra);
    }

    private static function respond(Response $r): void
    {
        if (!headers_sent()) {
            header('X-Request-Id: ' . App::requestId());
        }
        $r->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
    }
}
