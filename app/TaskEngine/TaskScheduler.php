<?php
declare(strict_types=1);

namespace App\TaskEngine;

use App\Core\Config;
use App\Core\Database;
use App\Orchestrator\EventManager;
use App\RateLimiter\RequestQueue;

/** Dipendenze, scelta del prossimo task e recupero dei task orfani. */
final class TaskScheduler
{
    public function __construct(private readonly EventManager $events = new EventManager())
    {
    }

    /** PENDING -> READY quando tutte le dipendenze sono COMPLETED (solo progetti attivi). @return int task resi pronti */
    public function refreshReadiness(): int
    {
        $ids = array_map('intval', array_column(Database::fetchAll(
            "SELECT t.id FROM tasks t JOIN projects p ON p.id = t.project_id
             WHERE t.status = 'PENDING' AND p.status IN ('PLANNING','RUNNING')
               AND NOT EXISTS (SELECT 1 FROM task_dependencies d JOIN tasks x ON x.id = d.depends_on_task_id
                               WHERE d.task_id = t.id AND x.status <> 'COMPLETED')"
        ), 'id'));
        if ($ids === []) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return Database::execute("UPDATE tasks SET status = 'READY' WHERE status = 'PENDING' AND id IN ({$in})", $ids);
    }

    /**
     * Prende il task pronto con priorita' piu' alta. Salta gli agenti occupati (stato o task in corso),
     * i progetti in pausa e i task in attesa di retry.
     *
     * @return array<string,mixed>|null task con 'attempt_id'
     */
    public function claimNext(string $worker): ?array
    {
        return Database::transaction(function () use ($worker): ?array {
            $id = Database::fetchValue(
                "SELECT t.id FROM tasks t
                 JOIN projects p ON p.id = t.project_id
                 JOIN agents a ON a.id = t.agent_id
                 WHERE t.status = 'READY' AND p.status IN ('PLANNING','RUNNING')
                   AND (t.not_before IS NULL OR t.not_before <= NOW(3))
                   AND t.attempts < t.max_attempts
                   AND a.is_active = 1 AND a.status IN ('idle','waiting','error')
                   AND NOT EXISTS (SELECT 1 FROM tasks r WHERE r.agent_id = t.agent_id AND r.status = 'RUNNING')
                 ORDER BY t.priority ASC, t.id ASC LIMIT 1 FOR UPDATE"
            );
            if ($id === null) {
                return null;
            }
            Database::execute(
                "UPDATE tasks SET status = 'RUNNING', locked_by = ?, locked_at = NOW(3), started_at = COALESCE(started_at, NOW(3)), attempts = attempts + 1 WHERE id = ?",
                [$worker, (int) $id]
            );
            $task = Database::fetchOne('SELECT * FROM tasks WHERE id = ?', [(int) $id]);
            $attemptId = Database::insert(
                'INSERT INTO task_attempts (task_id, attempt_no, agent_id, worker_name) VALUES (?, ?, ?, ?)',
                [(int) $id, (int) $task['attempts'], (int) $task['agent_id'], $worker]
            );
            $task['attempt_id'] = $attemptId;
            return $task;
        });
    }

    /**
     * Recupero: worker senza heartbeat -> DEAD; task RUNNING oltre il lease -> di nuovo READY;
     * richieste AI orfane -> di nuovo in coda. Le operazioni riprese sono idempotenti
     * (in Fase 4 i task producono solo testo, senza effetti collaterali esterni).
     *
     * @return int task recuperati
     */
    public function recoverOrphans(): int
    {
        $wf = (array) Config::get('workflow');
        Database::execute(
            "UPDATE worker_status SET status = 'DEAD' WHERE status IN ('RUNNING','IDLE','STOPPING') AND last_heartbeat_at < DATE_SUB(NOW(3), INTERVAL ? SECOND)",
            [(int) $wf['worker_dead_after_seconds']]
        );
        Database::execute("DELETE FROM worker_status WHERE status IN ('STOPPED','DEAD') AND last_heartbeat_at < DATE_SUB(NOW(3), INTERVAL 1 DAY)");
        $n = 0;
        $orphans = Database::fetchAll(
            "SELECT id, number, title, project_id, attempts, max_attempts FROM tasks WHERE status = 'RUNNING' AND locked_at < DATE_SUB(NOW(3), INTERVAL ? SECOND)",
            [(int) $wf['task_orphan_after_seconds']]
        );
        foreach ($orphans as $o) {
            // Il recupero rispetta il massimo dei tentativi: un task che continua a bloccarsi non gira all'infinito.
            $exhausted = (int) $o['attempts'] >= (int) $o['max_attempts'];
            $done = $exhausted
                ? Database::execute(
                    "UPDATE tasks SET status = 'FAILED', locked_by = NULL, locked_at = NULL, last_error = 'Interrotto piu\' volte senza completare: tentativi esauriti. Controlla il registro del task e premi Riprova.' WHERE id = ? AND status = 'RUNNING'",
                    [(int) $o['id']]
                )
                : Database::execute(
                    "UPDATE tasks SET status = 'READY', locked_by = NULL, locked_at = NULL, last_error = 'Ripreso dopo interruzione: il worker non rispondeva.' WHERE id = ? AND status = 'RUNNING'",
                    [(int) $o['id']]
                );
            if ($done > 0) {
                Database::execute("UPDATE task_attempts SET status = 'ABANDONED', finished_at = NOW(3) WHERE task_id = ? AND status = 'RUNNING'", [(int) $o['id']]);
                Database::execute("INSERT INTO task_logs (task_id, level, message) VALUES (?, 'warning', ?)", [(int) $o['id'], $exhausted ? 'Task fermato: tentativi esauriti dopo interruzioni ripetute.' : 'Task ripreso dopo interruzione.']);
                $this->events->emit($exhausted ? 'TASK_FAILED' : 'TASK_RECOVERED',
                    'Task #' . $o['number'] . ($exhausted ? ' fermato: tentativi esauriti dopo interruzioni ripetute.' : ' ripreso dopo un\'interruzione.'),
                    ['project_id' => (int) $o['project_id'], 'task_id' => (int) $o['id']]);
                $n++;
            }
        }
        (new RequestQueue())->recoverStale((int) $wf['task_orphan_after_seconds']);
        return $n;
    }
}
