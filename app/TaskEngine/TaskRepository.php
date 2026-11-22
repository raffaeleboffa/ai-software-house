<?php
declare(strict_types=1);

namespace App\TaskEngine;

use App\Core\Database;

final class TaskRepository
{
    private const UPDATABLE = ['title', 'description', 'agent_id', 'priority', 'status', 'needs_approval', 'attempts', 'max_attempts', 'last_error', 'not_before', 'locked_by', 'locked_at', 'started_at', 'completed_at'];

    /** @param array<string,mixed> $t @param list<int> $deps */
    public function create(array $t, array $deps = []): int
    {
        return Database::transaction(function () use ($t, $deps): int {
            // Il blocco della riga del progetto serializza la numerazione (1, 2, 3... per progetto).
            Database::fetchValue('SELECT id FROM projects WHERE id = ? FOR UPDATE', [$t['project_id']]);
            $number = (int) Database::fetchValue('SELECT COALESCE(MAX(number), 0) + 1 FROM tasks WHERE project_id = ?', [$t['project_id']]);
            $id = Database::insert(
                'INSERT INTO tasks (project_id, number, parent_task_id, title, description, phase, agent_id, priority, status, needs_approval, max_attempts)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$t['project_id'], $number, $t['parent_task_id'] ?? null, mb_substr($t['title'], 0, 190), $t['description'], $t['phase'], $t['agent_id'],
                    $t['priority'] ?? 4, $t['status'] ?? 'PENDING', !empty($t['needs_approval']) ? 1 : 0, $t['max_attempts'] ?? 3]
            );
            foreach (array_unique($deps) as $d) {
                Database::execute('INSERT IGNORE INTO task_dependencies (task_id, depends_on_task_id) VALUES (?, ?)', [$id, $d]);
            }
            return $id;
        });
    }

    /** Etichetta leggibile "#N" con il numero del task nel suo progetto. */
    public function label(int $id): string
    {
        return '#' . (int) Database::fetchValue('SELECT number FROM tasks WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByNumber(int $projectId, int $number): ?array
    {
        return Database::fetchOne('SELECT * FROM tasks WHERE project_id = ? AND number = ?', [$projectId, $number]);
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return Database::fetchOne(
            'SELECT t.*, a.name AS agent_name, r.slug AS role_slug FROM tasks t
             JOIN agents a ON a.id = t.agent_id JOIN agent_roles r ON r.id = a.role_id WHERE t.id = ?',
            [$id]
        );
    }

    /**
     * Aggiorna campi consentiti. Il valore speciale "NOW" imposta NOW(3).
     *
     * @param array<string,mixed> $fields
     */
    public function update(int $id, array $fields): void
    {
        $set = [];
        $p = [];
        foreach ($fields as $col => $val) {
            if (!in_array($col, self::UPDATABLE, true)) {
                throw new \InvalidArgumentException("Campo non aggiornabile: {$col}");
            }
            if ($val === 'NOW') {
                $set[] = "{$col} = NOW(3)";
            } else {
                $set[] = "{$col} = ?";
                $p[] = is_bool($val) ? (int) $val : $val;
            }
        }
        if ($set !== []) {
            $p[] = $id;
            Database::execute('UPDATE tasks SET ' . implode(', ', $set) . ' WHERE id = ?', $p);
        }
    }

    /** Rimette il task in coda tra $seconds secondi. */
    public function scheduleRetry(int $id, int $seconds, string $error, bool $countsAsAttempt = true): void
    {
        Database::execute(
            "UPDATE tasks SET status = 'READY', locked_by = NULL, locked_at = NULL, last_error = ?, not_before = DATE_ADD(NOW(3), INTERVAL ? SECOND),
                    attempts = GREATEST(0, attempts - ?) WHERE id = ?",
            [mb_substr($error, 0, 500), max(0, $seconds), $countsAsAttempt ? 0 : 1, $id]
        );
    }

    /** @return list<array<string,mixed>> */
    public function listForProject(int $projectId): array
    {
        $rows = Database::fetchAll(
            'SELECT t.id, t.number, t.parent_task_id, t.title, t.phase, t.agent_id, t.priority, t.status, t.needs_approval, t.attempts, t.max_attempts, t.last_error,
                    t.not_before, t.created_at, t.started_at, t.completed_at, a.name AS agent_name, r.slug AS role_slug
             FROM tasks t JOIN agents a ON a.id = t.agent_id JOIN agent_roles r ON r.id = a.role_id
             WHERE t.project_id = ? ORDER BY t.id',
            [$projectId]
        );
        $numById = [];
        foreach ($rows as $r) {
            $numById[(int) $r['id']] = (int) $r['number'];
        }
        $deps = [];
        foreach ($this->edges($projectId) as [$task, $dep]) {
            $deps[$task][] = $numById[$dep] ?? $dep;
        }
        foreach ($rows as &$r) {
            $r['depends_on'] = $deps[(int) $r['id']] ?? []; // numeri di progetto
        }
        return $rows;
    }

    /** @return list<array{0:int,1:int}> [task, dipende_da] */
    public function edges(int $projectId): array
    {
        $out = [];
        foreach (Database::fetchAll(
            'SELECT d.task_id, d.depends_on_task_id FROM task_dependencies d JOIN tasks t ON t.id = d.task_id WHERE t.project_id = ?',
            [$projectId]
        ) as $r) {
            $out[] = [(int) $r['task_id'], (int) $r['depends_on_task_id']];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> task da cui $id dipende */
    public function dependencies(int $id): array
    {
        return Database::fetchAll(
            'SELECT t.id, t.number, t.title, t.phase, t.agent_id, t.status, t.parent_task_id, t.priority FROM task_dependencies d JOIN tasks t ON t.id = d.depends_on_task_id WHERE d.task_id = ? ORDER BY t.id',
            [$id]
        );
    }

    /** @return list<array<string,mixed>> task che dipendono da $id */
    public function dependents(int $id): array
    {
        return Database::fetchAll(
            'SELECT t.id, t.number, t.title, t.phase, t.status FROM task_dependencies d JOIN tasks t ON t.id = d.task_id WHERE d.depends_on_task_id = ? ORDER BY t.id',
            [$id]
        );
    }

    /** Aggiunge una dipendenza verificando che il grafo resti un DAG. */
    public function addDependency(int $projectId, int $task, int $dependsOn): void
    {
        if (DagValidator::wouldCreateCycle($this->edges($projectId), $task, $dependsOn)) {
            throw new \DomainException("La dipendenza #{$task} -> #{$dependsOn} creerebbe un ciclo.");
        }
        Database::execute('INSERT IGNORE INTO task_dependencies (task_id, depends_on_task_id) VALUES (?, ?)', [$task, $dependsOn]);
    }

    /** @return array<string,int> conteggio per stato */
    public function counts(int $projectId): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT status, COUNT(*) AS n FROM tasks WHERE project_id = ? GROUP BY status', [$projectId]) as $r) {
            $out[$r['status']] = (int) $r['n'];
        }
        return $out;
    }

    public function saveResult(int $taskId, ?int $attemptId, string $content, ?string $completion, ?int $in, ?int $out, ?int $requestId): int
    {
        $summary = mb_substr(trim((string) preg_replace('/\s+/', ' ', $content)), 0, 500);
        return Database::insert(
            'INSERT INTO task_results (task_id, attempt_id, content, summary, completion_status, input_tokens, output_tokens, ai_request_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$taskId, $attemptId, $content, $summary, $completion, $in, $out, $requestId]
        );
    }

    /** @return array<string,mixed>|null */
    public function lastResult(int $taskId): ?array
    {
        return Database::fetchOne('SELECT * FROM task_results WHERE task_id = ? ORDER BY id DESC LIMIT 1', [$taskId]);
    }

    /** @return list<array<string,mixed>> */
    public function results(int $taskId): array
    {
        return Database::fetchAll('SELECT id, attempt_id, content, summary, completion_status, input_tokens, output_tokens, ai_request_id, created_at FROM task_results WHERE task_id = ? ORDER BY id DESC', [$taskId]);
    }

    public function addLog(int $taskId, string $level, string $message): void
    {
        Database::execute('INSERT INTO task_logs (task_id, level, message) VALUES (?, ?, ?)', [$taskId, $level, mb_substr($message, 0, 500)]);
    }

    /** @return list<array<string,mixed>> */
    public function logs(int $taskId): array
    {
        return Database::fetchAll('SELECT level, message, created_at FROM task_logs WHERE task_id = ? ORDER BY id DESC LIMIT 50', [$taskId]);
    }

    /** @return list<array<string,mixed>> */
    public function attempts(int $taskId): array
    {
        return Database::fetchAll('SELECT * FROM task_attempts WHERE task_id = ? ORDER BY id DESC LIMIT 20', [$taskId]);
    }

    public function finishAttempt(?int $attemptId, string $status, ?string $error = null, ?int $requestId = null): void
    {
        if ($attemptId === null) {
            return;
        }
        Database::execute(
            'UPDATE task_attempts SET status = ?, error = ?, ai_request_id = COALESCE(?, ai_request_id), finished_at = NOW(3) WHERE id = ?',
            [$status, $error === null ? null : mb_substr($error, 0, 500), $requestId, $attemptId]
        );
    }
}
