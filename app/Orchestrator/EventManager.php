<?php
declare(strict_types=1);

namespace App\Orchestrator;

use App\Core\Database;

/** Registro eventi consultabile con un cursore (id crescente): alimenta Activity Log e dashboard. */
final class EventManager
{
    /** @param array{project_id?:?int,task_id?:?int,agent_id?:?int,data?:array} $ctx */
    public function emit(string $type, string $message, array $ctx = []): int
    {
        $id = Database::insert(
            'INSERT INTO system_events (event_type, project_id, task_id, agent_id, message, data) VALUES (?, ?, ?, ?, ?, ?)',
            [$type, $ctx['project_id'] ?? null, $ctx['task_id'] ?? null, $ctx['agent_id'] ?? null, mb_substr($message, 0, 500),
                isset($ctx['data']) ? json_encode($ctx['data'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null]
        );
        try {
            (new \App\Notifications\NotificationManager())->fromEvent($type, $message, $ctx);
        } catch (\Throwable) {
            // un avviso mancato non deve mai interrompere l'orchestrazione
        }
        return $id;
    }

    /** @return list<array<string,mixed>> eventi con id > $afterId, dal piu' vecchio */
    public function since(int $afterId, int $limit = 100, ?int $projectId = null): array
    {
        $limit = max(1, min(500, $limit));
        if ($projectId !== null) {
            return Database::fetchAll("SELECT * FROM system_events WHERE id > ? AND project_id = ? ORDER BY id ASC LIMIT {$limit}", [$afterId, $projectId]);
        }
        return Database::fetchAll("SELECT * FROM system_events WHERE id > ? ORDER BY id ASC LIMIT {$limit}", [$afterId]);
    }

    /** @return list<array<string,mixed>> ultimi eventi, dal piu' recente */
    public function latest(int $limit = 30, ?int $projectId = null): array
    {
        $limit = max(1, min(200, $limit));
        if ($projectId !== null) {
            return Database::fetchAll("SELECT * FROM system_events WHERE project_id = ? ORDER BY id DESC LIMIT {$limit}", [$projectId]);
        }
        return Database::fetchAll("SELECT * FROM system_events ORDER BY id DESC LIMIT {$limit}");
    }
}
