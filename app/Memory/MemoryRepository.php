<?php
declare(strict_types=1);

namespace App\Memory;

use App\Core\Database;

final class MemoryRepository
{
    private const COLS = 'id, scope, scope_id, kind, title, content, tags, importance, source_agent_id, source_task_id, is_active, use_count, last_used_at, created_at, updated_at';

    /**
     * Candidate per il ranking: memorie dell'agente, del progetto e aziendali che contengono
     * almeno una parola chiave, piu' quelle essenziali (importanza 5).
     *
     * @param list<string> $keywords
     * @return list<array<string,mixed>>
     */
    public function candidates(?int $agentId, ?int $projectId, array $keywords, int $limit = 300): array
    {
        $scopeParts = ["scope = 'company'"];
        $params = [];
        if ($agentId !== null) {
            $scopeParts[] = "(scope = 'agent' AND scope_id = ?)";
            $params[] = $agentId;
        }
        if ($projectId !== null) {
            $scopeParts[] = "(scope = 'project' AND scope_id = ?)";
            $params[] = $projectId;
        }
        $match = ['importance >= 5'];
        foreach ($keywords as $k) {
            $like = '%' . addcslashes($k, '%_\\') . '%';
            $match[] = '(title LIKE ? OR content LIKE ? OR tags LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        $limit = max(1, min(1000, $limit));
        return Database::fetchAll(
            'SELECT ' . self::COLS . ' FROM memory_entries WHERE is_active = 1 AND (' . implode(' OR ', $scopeParts) . ') AND (' . implode(' OR ', $match) . ")
             ORDER BY importance DESC, updated_at DESC LIMIT {$limit}",
            $params
        );
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return Database::fetchOne('SELECT ' . self::COLS . ' FROM memory_entries WHERE id = ?', [$id]);
    }

    /** @param array<string,mixed> $d */
    public function create(array $d): int
    {
        return Database::insert(
            'INSERT INTO memory_entries (scope, scope_id, kind, title, content, tags, importance, source_agent_id, source_task_id, created_by_user)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$d['scope'], $d['scope_id'], $d['kind'], $d['title'], $d['content'], $d['tags'], $d['importance'],
                $d['source_agent_id'] ?? null, $d['source_task_id'] ?? null, $d['created_by_user'] ?? null]
        );
    }

    /** @param array<string,mixed> $d */
    public function update(int $id, array $d): void
    {
        $set = [];
        $p = [];
        foreach (['kind', 'title', 'content', 'tags', 'importance', 'is_active'] as $col) {
            if (array_key_exists($col, $d)) {
                $set[] = "{$col} = ?";
                $p[] = is_bool($d[$col]) ? (int) $d[$col] : $d[$col];
            }
        }
        if ($set !== []) {
            $p[] = $id;
            Database::execute('UPDATE memory_entries SET ' . implode(', ', $set) . ' WHERE id = ?', $p);
        }
    }

    /**
     * @param array{scope?:string,scope_id?:?int,kind?:string,q?:string,include_inactive?:bool,limit?:int} $f
     * @return list<array<string,mixed>>
     */
    public function search(array $f): array
    {
        $where = [];
        $p = [];
        if (empty($f['include_inactive'])) {
            $where[] = 'is_active = 1';
        }
        if (!empty($f['scope'])) {
            $where[] = 'scope = ?';
            $p[] = $f['scope'];
            if (array_key_exists('scope_id', $f) && $f['scope_id'] !== null) {
                $where[] = 'scope_id = ?';
                $p[] = $f['scope_id'];
            }
        }
        if (!empty($f['kind'])) {
            $where[] = 'kind = ?';
            $p[] = $f['kind'];
        }
        if (!empty($f['q'])) {
            $like = '%' . addcslashes((string) $f['q'], '%_\\') . '%';
            $where[] = '(title LIKE ? OR content LIKE ? OR tags LIKE ?)';
            array_push($p, $like, $like, $like);
        }
        $limit = max(1, min(200, (int) ($f['limit'] ?? 50)));
        return Database::fetchAll(
            'SELECT ' . self::COLS . ($where ? ' FROM memory_entries WHERE ' . implode(' AND ', $where) : ' FROM memory_entries') . " ORDER BY importance DESC, updated_at DESC LIMIT {$limit}",
            $p
        );
    }

    public function link(int $from, int $to, string $relation = 'related'): void
    {
        Database::execute('INSERT IGNORE INTO memory_relationships (from_id, to_id, relation) VALUES (?, ?, ?)', [$from, $to, $relation]);
    }

    /** Memorie collegate (in entrambe le direzioni) a quelle indicate, solo attive. @param list<int> $ids @return list<array<string,mixed>> */
    public function related(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return Database::fetchAll(
            'SELECT DISTINCT ' . implode(', ', array_map(static fn(string $c): string => 'm.' . trim($c), explode(',', self::COLS))) . "
             FROM memory_entries m
             JOIN memory_relationships r ON (r.to_id = m.id AND r.from_id IN ({$in})) OR (r.from_id = m.id AND r.to_id IN ({$in}))
             WHERE m.is_active = 1",
            array_merge($ids, $ids)
        );
    }

    /** @param list<int> $ids */
    public function touch(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        Database::execute("UPDATE memory_entries SET use_count = use_count + 1, last_used_at = UTC_TIMESTAMP() WHERE id IN ({$in})", $ids);
    }
}
