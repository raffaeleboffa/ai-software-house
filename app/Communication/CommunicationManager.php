<?php
declare(strict_types=1);

namespace App\Communication;

use App\Core\Database;

/** Comunicazioni persistenti tra agenti, utente e sistema. */
final class CommunicationManager
{
    public const TYPES = [
        'TASK_ASSIGNMENT', 'TASK_UPDATE', 'QUESTION', 'ANSWER', 'CODE_REVIEW', 'BUG_REPORT',
        'APPROVAL_REQUEST', 'APPROVAL', 'REJECTION', 'TECHNICAL_DECISION', 'BLOCKER', 'COMPLETION_REPORT',
    ];

    /**
     * @param array{type:string,sender:array{type:string,agent_id?:?int,user_id?:?int},recipient:array{type:string,agent_id?:?int},
     *              content:string,project_id?:?int,task_id?:?int,parent_id?:?int,priority?:int,visibility?:string} $m
     */
    public function send(array $m): int
    {
        if (!in_array($m['type'], self::TYPES, true)) {
            throw new \InvalidArgumentException('Tipo di messaggio sconosciuto: ' . $m['type']);
        }
        return Database::insert(
            'INSERT INTO agent_messages (project_id, task_id, parent_message_id, message_type, visibility, sender_type, sender_agent_id, sender_user_id,
                                         recipient_type, recipient_agent_id, priority, content)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $m['project_id'] ?? null, $m['task_id'] ?? null, $m['parent_id'] ?? null, $m['type'], $m['visibility'] ?? 'internal',
                $m['sender']['type'], $m['sender']['agent_id'] ?? null, $m['sender']['user_id'] ?? null,
                $m['recipient']['type'], $m['recipient']['agent_id'] ?? null, $m['priority'] ?? 4, mb_substr($m['content'], 0, 60000),
            ]
        );
    }

    /** @return list<array<string,mixed>> */
    public function forProject(int $projectId, string $visibility = 'all', int $afterId = 0, int $limit = 100): array
    {
        $limit = max(1, min(300, $limit));
        $where = 'm.project_id = ? AND m.id > ?';
        $p = [$projectId, $afterId];
        if (in_array($visibility, ['internal', 'user'], true)) {
            $where .= ' AND m.visibility = ?';
            $p[] = $visibility;
        }
        return Database::fetchAll(
            "SELECT m.id, m.task_id, tk.number AS task_number, m.message_type, m.visibility, m.sender_type, m.recipient_type, m.priority, m.content, m.read_at, m.created_at,
                    sa.name AS sender_name, ra.name AS recipient_name
             FROM agent_messages m
             LEFT JOIN tasks tk ON tk.id = m.task_id
             LEFT JOIN agents sa ON sa.id = m.sender_agent_id
             LEFT JOIN agents ra ON ra.id = m.recipient_agent_id
             WHERE {$where} ORDER BY m.id ASC LIMIT {$limit}",
            $p
        );
    }

    /** @return list<array<string,mixed>> ultimi messaggi (tutti i progetti), dal piu' recente */
    public function latest(int $limit = 40, string $visibility = 'all', ?int $projectId = null): array
    {
        $limit = max(1, min(200, $limit));
        $where = ['1 = 1'];
        $p = [];
        if (in_array($visibility, ['internal', 'user'], true)) {
            $where[] = 'm.visibility = ?';
            $p[] = $visibility;
        }
        if ($projectId !== null) {
            $where[] = 'm.project_id = ?';
            $p[] = $projectId;
        }
        return Database::fetchAll(
            'SELECT m.id, m.project_id, m.task_id, tk.number AS task_number, m.message_type, m.visibility, m.sender_type, m.recipient_type, m.content, m.created_at,
                    sa.name AS sender_name, ra.name AS recipient_name, pr.name AS project_name
             FROM agent_messages m
             LEFT JOIN tasks tk ON tk.id = m.task_id
             LEFT JOIN agents sa ON sa.id = m.sender_agent_id
             LEFT JOIN agents ra ON ra.id = m.recipient_agent_id
             LEFT JOIN projects pr ON pr.id = m.project_id
             WHERE ' . implode(' AND ', $where) . " ORDER BY m.id DESC LIMIT {$limit}",
            $p
        );
    }

    public function markRead(int $messageId): void
    {
        Database::execute('UPDATE agent_messages SET read_at = NOW(3) WHERE id = ? AND read_at IS NULL', [$messageId]);
    }
}
