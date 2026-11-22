<?php
declare(strict_types=1);

namespace App\Workers;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;

/** Stato, heartbeat e avvio/arresto dei worker. */
final class WorkerRegistry
{
    public function register(string $name, ?int $pid): void
    {
        Database::execute(
            "INSERT INTO worker_status (name, pid, status, stop_requested, started_at, last_heartbeat_at) VALUES (?, ?, 'IDLE', 0, NOW(3), NOW(3))
             ON DUPLICATE KEY UPDATE pid = VALUES(pid), status = 'IDLE', stop_requested = 0, current_task_id = NULL, last_error = NULL, started_at = NOW(3), last_heartbeat_at = NOW(3)",
            [$name, $pid]
        );
    }

    public function heartbeat(string $name, string $status, ?int $taskId): void
    {
        Database::execute(
            'INSERT INTO worker_status (name, pid, status, current_task_id, last_heartbeat_at) VALUES (?, ?, ?, ?, NOW(3))
             ON DUPLICATE KEY UPDATE status = IF(stop_requested = 1 AND VALUES(status) <> \'RUNNING\', \'STOPPING\', VALUES(status)), current_task_id = VALUES(current_task_id), last_heartbeat_at = NOW(3)',
            [$name, getmypid() ?: null, $status, $taskId]
        );
    }

    public function shouldStop(string $name): bool
    {
        return (int) Database::fetchValue('SELECT stop_requested FROM worker_status WHERE name = ?', [$name]) === 1;
    }

    public function taskDone(string $name): void
    {
        Database::execute('UPDATE worker_status SET tasks_done = tasks_done + 1, current_task_id = NULL WHERE name = ?', [$name]);
    }

    public function noteError(string $name, string $error): void
    {
        Database::execute('UPDATE worker_status SET last_error = ? WHERE name = ?', [mb_substr($error, 0, 255), $name]);
    }

    public function markStopped(string $name): void
    {
        Database::execute("UPDATE worker_status SET status = 'STOPPED', current_task_id = NULL, last_heartbeat_at = NOW(3) WHERE name = ?", [$name]);
    }

    /** @return list<array<string,mixed>> con numero del task nel suo progetto e nome del progetto */
    public function all(): array
    {
        $dead = (int) Config::get('workflow.worker_dead_after_seconds', 120);
        return Database::fetchAll(
            "SELECT w.name, w.pid, w.status, w.current_task_id, t.number AS task_number, p.name AS project_name,
                    w.stop_requested, w.tasks_done, w.last_error, w.started_at, w.last_heartbeat_at,
                    TIMESTAMPDIFF(SECOND, w.last_heartbeat_at, NOW(3)) AS heartbeat_age_s,
                    (w.status IN ('RUNNING','IDLE','STOPPING') AND w.last_heartbeat_at >= DATE_SUB(NOW(3), INTERVAL {$dead} SECOND)) AS alive
             FROM worker_status w
             LEFT JOIN tasks t ON t.id = w.current_task_id
             LEFT JOIN projects p ON p.id = t.project_id
             ORDER BY w.name"
        );
    }

    /** Rimuove un worker dall'elenco. Solo se non e' attivo: prima va fermato. */
    public function remove(string $name): bool
    {
        foreach ($this->all() as $w) {
            if ($w['name'] === $name) {
                if ((int) $w['alive'] === 1) {
                    throw new HttpException(409, 'Il worker e\' ancora attivo: fermalo prima di rimuoverlo.', 'WORKER_ALIVE');
                }
                return Database::execute('DELETE FROM worker_status WHERE name = ?', [$name]) > 0;
            }
        }
        return false;
    }

    /** Rimuove tutti i worker non attivi (fermati o che non rispondono). @return int rimossi */
    public function removeInactive(): int
    {
        $n = 0;
        foreach ($this->all() as $w) {
            if ((int) $w['alive'] !== 1) {
                $n += Database::execute('DELETE FROM worker_status WHERE name = ?', [$w['name']]);
            }
        }
        return $n;
    }

    /** Numero di worker che l'app deve mantenere attivi (0 = gestione manuale, nessun riavvio automatico). */
    public function desired(): int
    {
        $json = Database::fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'engine'");
        $d = is_string($json) ? json_decode($json, true) : null;
        return is_array($d) && isset($d['desired_workers']) ? max(0, min(4, (int) $d['desired_workers'])) : 0;
    }

    public function setDesired(int $n, ?int $userId = null): void
    {
        $n = max(0, min(4, $n));
        Database::execute(
            "INSERT INTO system_settings (setting_key, setting_value, updated_by) VALUES ('engine', ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)",
            [json_encode(['desired_workers' => $n]), $userId]
        );
    }

    public function aliveCount(): int
    {
        return count(array_filter($this->all(), static fn(array $w): bool => (int) $w['alive'] === 1 && $w['name'] !== 'browser'));
    }

    public function requestStopAll(): int
    {
        return Database::execute("UPDATE worker_status SET stop_requested = 1 WHERE status IN ('RUNNING','IDLE') AND name <> 'browser'");
    }

    /**
     * Avvia worker PHP CLI in background. Su Windows usa "start /B" con il php.exe di XAMPP.
     *
     * @return array{started:list<string>,errors:list<string>}
     */
    public function spawn(int $count, bool $confirm = true): array
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $fn = PHP_OS_FAMILY === 'Windows' ? 'popen' : 'exec';
        if (!function_exists($fn) || in_array($fn, $disabled, true)) {
            throw new HttpException(409, "La funzione PHP {$fn}() e' disabilitata: impossibile avviare worker in background. Usa \"Esegui dal browser\".", 'SPAWN_DISABLED');
        }
        $php = PhpLocator::cli();
        if ($php === null) {
            throw new HttpException(409, 'php.exe non trovato. Imposta PHP_CLI_PATH nel file .env (es. C:\\xampp\\php\\php.exe) oppure usa "Esegui dal browser".', 'PHP_CLI_NOT_FOUND');
        }

        $alive = array_column(array_filter($this->all(), static fn(array $w): bool => (int) $w['alive'] === 1), 'name');
        $started = [];
        $errors = [];
        $script = BASE_PATH . '/scripts/worker.php';
        for ($i = 1; $i <= 8 && count($started) < $count; $i++) {
            $name = 'worker-' . $i;
            if (in_array($name, $alive, true)) {
                continue;
            }
            $log = BASE_PATH . '/storage/logs/' . $name . '.log';
            if (PHP_OS_FAMILY === 'Windows') {
                $cmd = 'start "" /B "' . $php . '" -f "' . $script . '" -- --name=' . $name . ' > "' . $log . '" 2>&1';
                $h = @popen($cmd, 'r');
                if ($h === false) {
                    $errors[] = "Avvio di {$name} non riuscito.";
                    continue;
                }
                pclose($h);
            } else {
                exec('nohup ' . escapeshellarg($php) . ' -f ' . escapeshellarg($script) . ' -- --name=' . escapeshellarg($name) . ' > ' . escapeshellarg($log) . ' 2>&1 &');
            }
            $started[] = $name;
        }

        // Conferma: il worker si registra da solo appena parte.
        $deadline = microtime(true) + ($confirm ? 8 : 0);
        $confirmed = [];
        while ($started !== [] && microtime(true) < $deadline) {
            $seen = array_column(array_filter($this->all(), static fn(array $w): bool => (int) $w['alive'] === 1 && (int) $w['heartbeat_age_s'] <= 10), 'name');
            $confirmed = array_values(array_intersect($started, $seen));
            if (count($confirmed) === count($started)) {
                break;
            }
            usleep(400_000);
        }
        if (!$confirm) {
            return ['started' => $started, 'errors' => $errors];
        }
        foreach (array_diff($started, $confirmed) as $n) {
            $errors[] = "{$n}: avviato ma non confermato entro 8 secondi. Controlla storage/logs/{$n}.log oppure usa \"Esegui dal browser\".";
        }
        return ['started' => $confirmed, 'errors' => $errors];
    }
}
