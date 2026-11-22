<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\TaskEngine\TaskRepository;

/** Dataset per le esportazioni (CSV/JSON/Markdown). Tutto letto dal database. */
final class ExportService
{
    /** @return array{0:list<string>,1:list<list<mixed>>} */
    public function events(?int $projectId): array
    {
        $rows = Database::fetchAll(
            'SELECT e.id, e.created_at, e.event_type, p.name AS project, t.number AS task_number, e.message
             FROM system_events e LEFT JOIN projects p ON p.id = e.project_id LEFT JOIN tasks t ON t.id = e.task_id
             ' . ($projectId !== null ? 'WHERE e.project_id = ?' : '') . ' ORDER BY e.id DESC LIMIT 20000',
            $projectId !== null ? [$projectId] : []
        );
        return [['id', 'data_utc', 'tipo', 'progetto', 'task', 'messaggio'], array_map('array_values', $rows)];
    }

    /** @return array{0:list<string>,1:list<list<mixed>>} */
    public function messages(string $visibility, ?int $projectId): array
    {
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
        $rows = Database::fetchAll(
            'SELECT m.id, m.created_at, pr.name AS project, tk.number AS task_number, m.message_type, m.visibility,
                    COALESCE(sa.name, m.sender_type) AS mittente, COALESCE(ra.name, m.recipient_type) AS destinatario, m.priority, m.content
             FROM agent_messages m
             LEFT JOIN projects pr ON pr.id = m.project_id LEFT JOIN tasks tk ON tk.id = m.task_id
             LEFT JOIN agents sa ON sa.id = m.sender_agent_id LEFT JOIN agents ra ON ra.id = m.recipient_agent_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY m.id DESC LIMIT 20000',
            $p
        );
        return [['id', 'data_utc', 'progetto', 'task', 'tipo', 'visibilita', 'mittente', 'destinatario', 'priorita', 'contenuto'], array_map('array_values', $rows)];
    }

    /** @return array{0:list<string>,1:list<list<mixed>>} */
    public function logs(string $minLevel): array
    {
        $order = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3, 'critical' => 4];
        $min = $order[$minLevel] ?? 2;
        $levels = array_keys(array_filter($order, static fn(int $v): bool => $v >= $min));
        $in = implode(',', array_fill(0, count($levels), '?'));
        $rows = Database::fetchAll(
            "SELECT id, created_at, level, category, component, ref, message, exception_class, context FROM system_logs WHERE level IN ({$in}) ORDER BY id DESC LIMIT 20000",
            $levels
        );
        return [['id', 'data_utc', 'livello', 'categoria', 'componente', 'rif', 'messaggio', 'eccezione', 'contesto'], array_map('array_values', $rows)];
    }

    /** @return array{0:list<string>,1:list<list<mixed>>} */
    public function aiRequests(): array
    {
        $rows = Database::fetchAll(
            "SELECT r.id, r.queued_at, r.status, r.completion_status, a.name AS agente, p.name AS progetto, t.number AS task, m.model_id AS modello,
                    r.priority, r.attempts, r.input_tokens, r.output_tokens, r.estimated_input_tokens, r.exec_ms, r.wait_ms, r.error_code, r.error_message
             FROM ai_requests r LEFT JOIN agents a ON a.id = r.agent_id LEFT JOIN projects p ON p.id = r.project_id
             LEFT JOIN tasks t ON t.id = r.task_id LEFT JOIN provider_models m ON m.id = r.model_row_id ORDER BY r.id DESC LIMIT 20000"
        );
        return [['id', 'data_utc', 'stato', 'esito', 'agente', 'progetto', 'task', 'modello', 'priorita', 'tentativi', 'token_in', 'token_out', 'token_in_stimati', 'durata_ms', 'attesa_ms', 'errore', 'messaggio_errore'], array_map('array_values', $rows)];
    }

    /** @return array<string,mixed> configurazione degli agenti (nessun segreto) */
    public function agents(): array
    {
        $repo = new \App\Agents\AgentRepository();
        $out = [];
        foreach ($repo->listWithStats() as $row) {
            $a = $repo->full((int) $row['id']);
            if ($a === null) {
                continue;
            }
            $out[] = ['name' => $a['name'], 'role' => $a['role_slug'], 'description' => $a['description'], 'system_prompt' => $a['system_prompt'], 'competencies' => $a['competencies'],
                'permissions' => $a['permissions'], 'config' => $a['config'], 'is_active' => (bool) $a['is_active']];
        }
        return ['exported_at' => gmdate('c'), 'agents' => $out];
    }

    /** @return array<string,mixed> */
    public function memory(?string $scope): array
    {
        $rows = Database::fetchAll(
            'SELECT id, scope, scope_id, kind, title, content, tags, importance, use_count, is_active, created_at, updated_at FROM memory_entries' . ($scope ? ' WHERE scope = ?' : '') . ' ORDER BY id',
            $scope ? [$scope] : []
        );
        return ['exported_at' => gmdate('c'), 'entries' => $rows];
    }

    /** @return array<string,mixed> */
    public function projectData(int $id): array
    {
        $project = Database::fetchOne('SELECT * FROM projects WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Progetto non trovato.', 'NOT_FOUND');
        $tasks = (new TaskRepository())->listForProject($id);
        foreach ($tasks as &$t) {
            $r = (new TaskRepository())->lastResult((int) $t['id']);
            $t['result'] = $r['content'] ?? null;
            $t['result_tokens'] = $r ? ['in' => $r['input_tokens'], 'out' => $r['output_tokens']] : null;
        }
        unset($t);
        $files = [];
        try {
            $files = Database::fetchAll(
                'SELECT f.path, f.size_bytes, v.version_no, f.updated_at FROM workspace_files f JOIN file_versions v ON v.id = f.current_version_id WHERE f.project_id = ? AND f.is_deleted = 0 ORDER BY f.path',
                [$id]
            );
        } catch (\Throwable) {
        }
        return [
            'exported_at' => gmdate('c'), 'project' => $project, 'tasks' => $tasks,
            'messages' => (new \App\Communication\CommunicationManager())->forProject($id, 'all', 0, 300),
            'events' => array_reverse((new \App\Orchestrator\EventManager())->latest(300, $id)),
            'files' => $files,
        ];
    }

    public function projectMarkdown(int $id): string
    {
        $d = $this->projectData($id);
        $p = $d['project'];
        $md = ["# Progetto: {$p['name']}", '', "- Stato: **{$p['status']}** · fase: {$p['phase']}", "- Creato: {$p['created_at']} UTC" . ($p['completed_at'] ? " · terminato: {$p['completed_at']} UTC" : ''), "- Esportato: {$d['exported_at']}", '',
            '## Richiesta originale', '', trim((string) $p['brief']), ''];
        if ($p['plan_summary']) {
            array_push($md, '## Sintesi del piano', '', (string) $p['plan_summary'], '');
        }
        array_push($md, '## Task', '', '| # | Titolo | Fase | Agente | Stato | Tentativi | Dipende da |', '|---|---|---|---|---|---|---|');
        foreach ($d['tasks'] as $t) {
            $md[] = '| ' . $t['number'] . ' | ' . str_replace('|', '\\|', (string) $t['title']) . ' | ' . $t['phase'] . ' | ' . $t['agent_name'] . ' | ' . $t['status'] . ' | ' . $t['attempts'] . '/' . $t['max_attempts'] . ' | '
                . ($t['depends_on'] ? implode(', ', array_map(static fn($x): string => '#' . $x, $t['depends_on'])) : '-') . ' |';
        }
        $md[] = '';
        if ($d['files'] !== []) {
            array_push($md, '## File del workspace', '');
            foreach ($d['files'] as $f) {
                $md[] = "- `{$f['path']}` (v{$f['version_no']}, {$f['size_bytes']} byte)";
            }
            $md[] = '';
        }
        array_push($md, '## Risultati dei task', '');
        foreach ($d['tasks'] as $t) {
            array_push($md, "### #{$t['number']} {$t['title']}", '', "_{$t['agent_name']} · {$t['phase']} · {$t['status']}_" . ($t['last_error'] ? " — {$t['last_error']}" : ''), '');
            $md[] = $t['result'] !== null ? trim((string) $t['result']) : '_Nessun risultato._';
            $md[] = '';
        }
        array_push($md, '## Conversazione con l\'utente', '');
        foreach ($d['messages'] as $m) {
            if ($m['visibility'] === 'user') {
                $md[] = '**' . ($m['sender_type'] === 'user' ? 'Tu' : ($m['sender_name'] ?? 'Sistema')) . '** (' . $m['message_type'] . ', ' . $m['created_at'] . '): ' . trim((string) $m['content']);
                $md[] = '';
            }
        }
        array_push($md, '## Eventi', '');
        foreach ($d['events'] as $e) {
            $md[] = '- ' . $e['created_at'] . ' · ' . $e['event_type'] . ' · ' . $e['message'];
        }
        return implode("\n", $md) . "\n";
    }
}
