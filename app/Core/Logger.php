<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Log centralizzato: scrive su system_logs; se il DB non e' disponibile
 * ripiega su un file JSON-lines in storage/logs. Non lancia mai eccezioni.
 */
final class Logger
{
    private const LEVELS = ['debug' => 100, 'info' => 200, 'warning' => 300, 'error' => 400, 'critical' => 500];
    private const SENSITIVE = '/pass|secret|token|api[_-]?key|authorization|cookie|credential/i';

    public static function debug(string $m, array $c = [], string $component = 'app', string $category = 'GENERAL'): ?string
    {
        return self::log('debug', $m, $c, $component, $category);
    }

    public static function info(string $m, array $c = [], string $component = 'app', string $category = 'GENERAL'): ?string
    {
        return self::log('info', $m, $c, $component, $category);
    }

    public static function warning(string $m, array $c = [], string $component = 'app', string $category = 'GENERAL'): ?string
    {
        return self::log('warning', $m, $c, $component, $category);
    }

    public static function error(string $m, array $c = [], string $component = 'app', string $category = 'GENERAL'): ?string
    {
        return self::log('error', $m, $c, $component, $category);
    }

    public static function critical(string $m, array $c = [], string $component = 'app', string $category = 'GENERAL'): ?string
    {
        return self::log('critical', $m, $c, $component, $category);
    }

    public static function exception(\Throwable $e, string $component = 'app', string $category = 'GENERAL', array $context = [], string $level = 'error'): ?string
    {
        $context['exception'] = $e;
        return self::log($level, $e->getMessage(), $context, $component, $category);
    }

    /**
     * Chiavi di contesto speciali: project_id, task_id, agent_id (colonne dedicate),
     * exception (Throwable). Restituisce un riferimento da mostrare all'utente.
     */
    public static function log(string $level, string $message, array $context = [], string $component = 'app', string $category = 'GENERAL'): ?string
    {
        try {
            $min = self::LEVELS[(string) Config::get('logging.level', 'info')] ?? 200;
            if ((self::LEVELS[$level] ?? 200) < $min) {
                return null;
            }

            $ref = bin2hex(random_bytes(8));
            $projectId = isset($context['project_id']) ? (int) $context['project_id'] : null;
            $taskId    = isset($context['task_id']) ? (int) $context['task_id'] : null;
            $agentId   = isset($context['agent_id']) ? (int) $context['agent_id'] : null;
            unset($context['project_id'], $context['task_id'], $context['agent_id']);

            $exClass = null;
            $trace = null;
            if (isset($context['exception']) && $context['exception'] instanceof \Throwable) {
                $ex = $context['exception'];
                $exClass = $ex::class;
                $trace = substr($ex->getFile() . ':' . $ex->getLine() . "\n" . $ex->getTraceAsString(), 0, 20000);
                unset($context['exception']);
            }

            $json = json_encode(
                self::redact($context),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
            );
            $json = ($json === false || $json === '[]') ? null : substr($json, 0, 16000);
            if ($json !== null) {
                // Il taglio a 16000 caratteri puo' spezzare il JSON: in tal caso lo si sostituisce.
                json_decode($json);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $json = json_encode(['truncated' => true]);
                }
            }

            $row = [
                'ref' => $ref, 'level' => $level, 'category' => $category, 'component' => $component,
                'message' => substr($message, 0, 4000), 'context' => $json,
                'exception_class' => $exClass, 'stack_trace' => $trace,
                'project_id' => $projectId, 'task_id' => $taskId, 'agent_id' => $agentId,
            ];

            try {
                Database::execute(
                    'INSERT INTO system_logs (ref, level, category, component, message, context, exception_class, stack_trace, project_id, task_id, agent_id)
                     VALUES (:ref, :level, :category, :component, :message, :context, :exception_class, :stack_trace, :project_id, :task_id, :agent_id)',
                    $row
                );
            } catch (\Throwable) {
                self::writeFile($row);
            }
            return $ref;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function writeFile(array $row): void
    {
        $dir = (string) Config::get('logging.file_dir', BASE_PATH . '/storage/logs');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $row['created_at'] = gmdate('c');
        @file_put_contents(
            $dir . '/app-' . gmdate('Y-m-d') . '.log',
            json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n",
            FILE_APPEND | LOCK_EX
        );
    }

    private static function redact(mixed $value, int $depth = 0): mixed
    {
        if (!is_array($value) || $depth > 6) {
            return is_scalar($value) || $value === null ? $value : '[omitted]';
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = (is_string($k) && preg_match(self::SENSITIVE, $k)) ? '[REDACTED]' : self::redact($v, $depth + 1);
        }
        return $out;
    }
}
