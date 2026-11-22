<?php
declare(strict_types=1);

namespace App\Core;

final class ErrorHandler
{
    private static bool $cli = false;

    public static function register(bool $cli): void
    {
        self::$cli = $cli;
        error_reporting(E_ALL);
        ini_set('display_errors', '0');
        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    public static function handleError(int $no, string $str, string $file, int $line): bool
    {
        if (!(error_reporting() & $no)) {
            return false;
        }
        throw new \ErrorException($str, 0, $no, $file, $line);
    }

    public static function handleException(\Throwable $e): void
    {
        if (self::$cli) {
            Logger::exception($e, 'cli', 'WORKER_ERROR', [], 'critical');
            fwrite(STDERR, '[ERRORE] ' . $e::class . ': ' . $e->getMessage() . "\n");
            exit(1);
        }
        self::toResponse($e)->withSecurityHeaders()->send();
    }

    public static function handleShutdown(): void
    {
        $err = error_get_last();
        if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            Logger::log('critical', $err['message'], ['file' => $err['file'], 'line' => $err['line']], 'php', 'WORKER_ERROR');
        }
    }

    public static function toResponse(\Throwable $e): Response
    {
        if ($e instanceof HttpException) {
            $ref = $e->status >= 500 ? Logger::exception($e, 'http', $e->category) : null;
            $error = ['code' => $e->errorCode, 'message' => $e->getMessage()];
            if ($e->details !== []) {
                $error['details'] = $e->details;
            }
            if ($ref !== null) {
                $error['ref'] = $ref;
            }
            return Response::json(['error' => $error], $e->status, $e->headers);
        }

        $category = $e instanceof \PDOException ? 'DATABASE_ERROR' : 'TASK_ERROR';
        $ref = Logger::exception($e, 'http', $category, [], 'critical');
        $error = ['code' => 'INTERNAL_ERROR', 'message' => 'Errore interno del server.'];
        if ($ref !== null) {
            $error['ref'] = $ref;
        }
        if (Config::get('app.debug') === true) {
            $error['debug'] = ['exception' => $e::class, 'message' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()];
        }
        return Response::json(['error' => $error], 500);
    }
}
