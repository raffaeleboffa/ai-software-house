<?php
declare(strict_types=1);

namespace App\RateLimiter;

use App\Core\Database;
use App\Providers\TokenEstimator;

/** Coda persistente delle richieste AI (tabella ai_requests). */
final class RequestQueue
{
    public const P_PROJECT_MANAGER = 1;
    public const P_BLOCKING = 2;
    public const P_CRITICAL_FIX = 3;
    public const P_DEVELOPMENT = 4;
    public const P_REVIEW = 5;
    public const P_SECONDARY = 6;

    /**
     * @param array<string,mixed> $s provider_id, messages (obbligatori); model_row_id, agent_id, project_id,
     *                               task_id, priority, max_output_tokens, temperature, parent_request_id, purpose
     */
    public function enqueue(array $s): int
    {
        $messages = $s['messages'] ?? null;
        if (!is_array($messages) || $messages === []) {
            throw new \InvalidArgumentException('messages obbligatorio.');
        }
        foreach ($messages as $m) {
            if (!is_array($m) || !in_array($m['role'] ?? null, ['system', 'user', 'assistant'], true) || !is_string($m['content'] ?? null)) {
                throw new \InvalidArgumentException('Ogni messaggio richiede role (system|user|assistant) e content testuale.');
            }
        }
        $priority = (int) ($s['priority'] ?? self::P_DEVELOPMENT);
        if ($priority < 1 || $priority > 6) {
            throw new \InvalidArgumentException('priority deve essere tra 1 e 6.');
        }
        $json = json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return Database::insert(
            'INSERT INTO ai_requests (parent_request_id, agent_id, project_id, task_id, purpose, provider_id, model_row_id, priority,
                                      messages, temperature, max_output_tokens, estimated_input_tokens)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $s['parent_request_id'] ?? null, $s['agent_id'] ?? null, $s['project_id'] ?? null, $s['task_id'] ?? null,
                isset($s['purpose']) ? mb_substr((string) $s['purpose'], 0, 60) : null,
                (int) $s['provider_id'], $s['model_row_id'] ?? null, $priority, $json,
                $s['temperature'] ?? null, max(1, (int) ($s['max_output_tokens'] ?? 1024)),
                TokenEstimator::estimateMessages($messages),
            ]
        );
    }

    /**
     * Prende la prossima richiesta pronta (priorita' con "aging": ogni 10 minuti in coda
     * guadagna un livello, cosi' le richieste secondarie non restano in attesa all'infinito).
     *
     * @return array<string,mixed>|null
     */
    public function claim(string $workerId, ?int $onlyId = null): ?array
    {
        return Database::transaction(function () use ($workerId, $onlyId): ?array {
            $sql = "SELECT id FROM ai_requests
                    WHERE status = 'QUEUED' AND (not_before IS NULL OR not_before <= NOW(3))" . ($onlyId !== null ? ' AND id = ?' : '') . "
                    ORDER BY GREATEST(1, CAST(priority AS SIGNED) - FLOOR(TIMESTAMPDIFF(MINUTE, queued_at, NOW(3)) / 10)) ASC, queued_at ASC, id ASC
                    LIMIT 1 FOR UPDATE";
            $id = Database::fetchValue($sql, $onlyId !== null ? [$onlyId] : []);
            if ($id === null) {
                return null;
            }
            Database::execute(
                "UPDATE ai_requests SET status = 'RUNNING', locked_by = ?, locked_at = NOW(3), started_at = COALESCE(started_at, NOW(3)) WHERE id = ?",
                [$workerId, (int) $id]
            );
            return $this->find((int) $id);
        });
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return Database::fetchOne('SELECT * FROM ai_requests WHERE id = ?', [$id]);
    }

    /** Millisecondi prima che una richiesta in coda sia pronta (0 = subito). */
    public function msUntilReady(int $id): int
    {
        $us = Database::fetchValue('SELECT TIMESTAMPDIFF(MICROSECOND, NOW(3), not_before) FROM ai_requests WHERE id = ?', [$id]);
        return $us === null ? 0 : max(0, (int) ceil(((int) $us) / 1000));
    }

    /** Rimette in coda le richieste RUNNING rimaste orfane (worker morto). */
    public function recoverStale(int $olderThanSeconds = 300): int
    {
        return Database::execute(
            "UPDATE ai_requests SET status = 'QUEUED', locked_by = NULL, locked_at = NULL
             WHERE status = 'RUNNING' AND locked_at < DATE_SUB(NOW(3), INTERVAL ? SECOND)",
            [$olderThanSeconds]
        );
    }

    public function cancel(int $id): bool
    {
        return Database::execute(
            "UPDATE ai_requests SET status = 'CANCELLED', finished_at = NOW(3) WHERE id = ? AND status = 'QUEUED'",
            [$id]
        ) > 0;
    }
}
