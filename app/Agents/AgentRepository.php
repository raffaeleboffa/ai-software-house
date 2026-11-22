<?php
declare(strict_types=1);

namespace App\Agents;

use App\Core\Database;

final class AgentRepository
{
    /** @return list<array<string,mixed>> */
    public function roles(): array
    {
        $rows = Database::fetchAll('SELECT * FROM agent_roles ORDER BY id');
        foreach ($rows as &$r) {
            $r['default_competencies'] = self::decodeList($r['default_competencies']);
            $r['default_permissions'] = self::decodeList($r['default_permissions']);
        }
        return $rows;
    }

    /** @return array<string,mixed>|null */
    public function role(int $id): ?array
    {
        foreach ($this->roles() as $r) {
            if ((int) $r['id'] === $id) {
                return $r;
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    public function roleBySlug(string $slug): ?array
    {
        return Database::fetchOne('SELECT * FROM agent_roles WHERE slug = ?', [$slug]);
    }

    /** @param array<string,mixed> $d */
    public function createRole(array $d): int
    {
        return Database::insert(
            'INSERT INTO agent_roles (slug, name, description, default_priority, default_purpose, default_prompt, default_competencies, default_permissions, default_temperature, default_max_output, is_builtin)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)',
            [$d['slug'], $d['name'], $d['description'], $d['priority'], $d['purpose'], $d['prompt'],
                json_encode($d['competencies'], JSON_UNESCAPED_UNICODE), json_encode($d['permissions']), $d['temperature'], $d['max_output']]
        );
    }

    /** @return list<array<string,mixed>> */
    public function listWithStats(): array
    {
        return Database::fetchAll(
            'SELECT a.id, a.name, a.slug, a.description, a.status, a.is_active, a.last_activity_at, a.tasks_completed, a.current_task_id,
                    r.id AS role_id, r.name AS role_name, r.slug AS role_slug, r.default_priority AS priority,
                    c.model_row_id, c.preferred_purpose, m.model_id,
                    COALESCE(u.tin, 0) AS tokens_in, COALESCE(u.tout, 0) AS tokens_out, COALESCE(u.runs, 0) AS runs
             FROM agents a
             JOIN agent_roles r ON r.id = a.role_id
             LEFT JOIN agent_configurations c ON c.agent_id = a.id
             LEFT JOIN provider_models m ON m.id = c.model_row_id
             LEFT JOIN (SELECT agent_id, SUM(input_tokens) AS tin, SUM(output_tokens) AS tout, COUNT(*) AS runs
                        FROM ai_usage WHERE agent_id IS NOT NULL GROUP BY agent_id) u ON u.agent_id = a.id
             ORDER BY a.id'
        );
    }

    /** @return array<string,mixed>|null agente con ruolo, configurazione, permessi e competenze */
    public function full(int $id): ?array
    {
        $a = Database::fetchOne(
            'SELECT a.*, r.name AS role_name, r.slug AS role_slug, r.default_priority AS priority
             FROM agents a JOIN agent_roles r ON r.id = a.role_id WHERE a.id = ?',
            [$id]
        );
        if ($a === null) {
            return null;
        }
        $a['competencies'] = self::decodeList($a['competencies']);
        $a['config'] = Database::fetchOne('SELECT * FROM agent_configurations WHERE agent_id = ?', [$id]) ?? [];
        $a['permissions'] = array_column(Database::fetchAll('SELECT permission FROM agent_permissions WHERE agent_id = ? ORDER BY permission', [$id]), 'permission');
        return $a;
    }

    public function slugExists(string $slug, ?int $exceptId = null): bool
    {
        return (int) Database::fetchValue('SELECT COUNT(*) FROM agents WHERE slug = ? AND id <> ?', [$slug, $exceptId ?? 0]) > 0;
    }

    /**
     * @param array<string,mixed> $a  role_id, name, slug, description, system_prompt, competencies
     * @param array<string,mixed> $c  configurazione
     * @param list<string> $permissions
     */
    public function create(array $a, array $c, array $permissions, ?int $userId): int
    {
        return Database::transaction(function () use ($a, $c, $permissions, $userId): int {
            $id = Database::insert(
                'INSERT INTO agents (role_id, name, slug, description, system_prompt, competencies, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$a['role_id'], $a['name'], $a['slug'], $a['description'], $a['system_prompt'], json_encode($a['competencies'], JSON_UNESCAPED_UNICODE), $userId]
            );
            Database::execute(
                'INSERT INTO agent_configurations (agent_id, provider_id, model_row_id, preferred_purpose, temperature, max_output_tokens, token_budget_task, memory_top_k, memory_char_budget)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $c['provider_id'], $c['model_row_id'], $c['preferred_purpose'], $c['temperature'], $c['max_output_tokens'], $c['token_budget_task'], $c['memory_top_k'], $c['memory_char_budget']]
            );
            $this->setPermissions($id, $permissions);
            return $id;
        });
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $c @param list<string>|null $permissions */
    public function update(int $id, array $a, array $c, ?array $permissions): void
    {
        Database::transaction(function () use ($id, $a, $c, $permissions): void {
            $set = [];
            $p = [];
            foreach (['name', 'description', 'system_prompt'] as $col) {
                if (array_key_exists($col, $a)) {
                    $set[] = "{$col} = ?";
                    $p[] = $a[$col];
                }
            }
            if (array_key_exists('competencies', $a)) {
                $set[] = 'competencies = ?';
                $p[] = json_encode($a['competencies'], JSON_UNESCAPED_UNICODE);
            }
            if ($set !== []) {
                $p[] = $id;
                Database::execute('UPDATE agents SET ' . implode(', ', $set) . ' WHERE id = ?', $p);
            }
            $set = [];
            $p = [];
            foreach (['provider_id', 'model_row_id', 'preferred_purpose', 'temperature', 'max_output_tokens', 'token_budget_task', 'memory_top_k', 'memory_char_budget'] as $col) {
                if (array_key_exists($col, $c)) {
                    $set[] = "{$col} = ?";
                    $p[] = $c[$col];
                }
            }
            if ($set !== []) {
                $p[] = $id;
                Database::execute('UPDATE agent_configurations SET ' . implode(', ', $set) . ' WHERE agent_id = ?', $p);
            }
            if ($permissions !== null) {
                $this->setPermissions($id, $permissions);
            }
        });
    }

    /** @param list<string> $permissions */
    private function setPermissions(int $id, array $permissions): void
    {
        Database::execute('DELETE FROM agent_permissions WHERE agent_id = ?', [$id]);
        foreach (array_unique($permissions) as $perm) {
            Database::execute('INSERT INTO agent_permissions (agent_id, permission) VALUES (?, ?)', [$id, $perm]);
        }
    }

    public function setActive(int $id, bool $active): void
    {
        Database::execute(
            'UPDATE agents SET is_active = ?, status = ?, status_since = NOW(3) WHERE id = ?',
            [$active ? 1 : 0, $active ? 'idle' : 'offline', $id]
        );
    }

    public function hasPermission(int $agentId, string $permission): bool
    {
        return (int) Database::fetchValue(
            'SELECT COUNT(*) FROM agent_permissions ap JOIN agents a ON a.id = ap.agent_id WHERE ap.agent_id = ? AND ap.permission = ? AND a.is_active = 1',
            [$agentId, $permission]
        ) > 0;
    }

    /**
     * Prende l'agente per un'esecuzione: un solo lavoro alla volta. Uno stato "working" piu' vecchio
     * di $staleSeconds viene considerato orfano e recuperato.
     */
    public function claimForRun(int $id, int $staleSeconds): bool
    {
        return Database::execute(
            "UPDATE agents SET status = 'working', status_since = NOW(3), last_activity_at = NOW(3)
             WHERE id = ? AND is_active = 1
               AND (status IN ('idle','waiting','error') OR (status = 'working' AND status_since < DATE_SUB(NOW(3), INTERVAL ? SECOND)))",
            [$id, $staleSeconds]
        ) > 0;
    }

    public function release(int $id, string $status, bool $taskCompleted = false): void
    {
        Database::execute(
            'UPDATE agents SET status = ?, status_since = NOW(3), last_activity_at = NOW(3), tasks_completed = tasks_completed + ? WHERE id = ? AND is_active = 1',
            [$status, $taskCompleted ? 1 : 0, $id]
        );
    }

    public function logActivity(int $agentId, string $type, string $message, array $extra = []): void
    {
        Database::execute(
            'INSERT INTO agent_activity (agent_id, project_id, task_id, event_type, message, ai_request_id, input_tokens, output_tokens) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$agentId, $extra['project_id'] ?? null, $extra['task_id'] ?? null, $type, mb_substr($message, 0, 500),
                $extra['ai_request_id'] ?? null, $extra['input_tokens'] ?? null, $extra['output_tokens'] ?? null]
        );
    }

    /** @return list<array<string,mixed>> */
    public function recentActivity(int $agentId, int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        return Database::fetchAll("SELECT * FROM agent_activity WHERE agent_id = ? ORDER BY id DESC LIMIT {$limit}", [$agentId]);
    }

    /** @return list<string> */
    public static function decodeList(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $d = json_decode($json, true);
        return is_array($d) ? array_values(array_map('strval', $d)) : [];
    }
}
