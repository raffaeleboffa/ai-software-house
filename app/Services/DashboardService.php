<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Orchestrator\EventManager;
use App\Workers\WorkerRegistry;

/** Dati della Panoramica: tutto letto dal database, nessun valore inventato. */
final class DashboardService
{
    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        $workers = new WorkerRegistry();
        $alive = $workers->aliveCount();

        $projectCounts = [];
        foreach (Database::fetchAll('SELECT status, COUNT(*) AS n FROM projects GROUP BY status') as $r) {
            $projectCounts[$r['status']] = (int) $r['n'];
        }
        $agentCounts = [];
        foreach (Database::fetchAll("SELECT IF(is_active = 1, status, 'offline') AS s, COUNT(*) AS n FROM agents GROUP BY s") as $r) {
            $agentCounts[$r['s']] = (int) $r['n'];
        }
        $taskCounts = [];
        foreach (Database::fetchAll("SELECT t.status, COUNT(*) AS n FROM tasks t JOIN projects p ON p.id = t.project_id WHERE p.status NOT IN ('COMPLETED','CANCELLED') GROUP BY t.status") as $r) {
            $taskCounts[$r['status']] = (int) $r['n'];
        }

        $activeProjects = Database::fetchAll(
            "SELECT p.id, p.name, p.status, p.phase,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status <> 'CANCELLED') AS tasks_total,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'COMPLETED') AS tasks_done
             FROM projects p WHERE p.status IN ('PLANNING','AWAITING_APPROVAL','RUNNING','PAUSED') ORDER BY p.id DESC LIMIT 6"
        );

        $working = Database::fetchAll(
            "SELECT a.id, a.name, r.name AS role_name,
                    (SELECT t.number FROM tasks t WHERE t.agent_id = a.id AND t.status = 'RUNNING' ORDER BY t.id LIMIT 1) AS task_number,
                    (SELECT t.title FROM tasks t WHERE t.agent_id = a.id AND t.status = 'RUNNING' ORDER BY t.id LIMIT 1) AS task_title
             FROM agents a JOIN agent_roles r ON r.id = a.role_id WHERE a.is_active = 1 AND a.status = 'working' ORDER BY a.id"
        );

        // Cio' che richiede l'attenzione dell'utente, in ordine di urgenza.
        $attention = [];
        foreach (Database::fetchAll("SELECT id, name FROM projects WHERE status = 'AWAITING_APPROVAL' ORDER BY id DESC LIMIT 5") as $p) {
            $attention[] = ['kind' => 'approve_plan', 'text' => 'Il piano del progetto "' . $p['name'] . '" attende la tua approvazione.', 'project_id' => (int) $p['id']];
        }
        foreach (Database::fetchAll("SELECT pp.project_id, p.name FROM project_proposals pp JOIN projects p ON p.id = pp.project_id WHERE pp.status = 'PENDING' ORDER BY pp.id DESC LIMIT 5") as $pp) {
            $attention[] = ['kind' => 'approve_proposal', 'text' => 'Il PM ha proposto nuovi task per "' . $pp['name'] . '": attende la tua approvazione.', 'project_id' => (int) $pp['project_id']];
        }
        foreach (Database::fetchAll(
            "SELECT t.id, t.number, t.title, t.status, t.last_error, t.project_id, p.name AS project_name
             FROM tasks t JOIN projects p ON p.id = t.project_id
             WHERE t.status IN ('REVIEW','BLOCKED','FAILED') AND p.status NOT IN ('COMPLETED','CANCELLED')
             ORDER BY FIELD(t.status, 'REVIEW', 'BLOCKED', 'FAILED'), t.id DESC LIMIT 8"
        ) as $t) {
            $label = ['REVIEW' => 'attende la tua approvazione', 'BLOCKED' => 'e\' bloccato', 'FAILED' => 'e\' fallito'][$t['status']];
            $attention[] = ['kind' => 'task_' . strtolower($t['status']), 'text' => 'Task #' . $t['number'] . ' "' . $t['title'] . '" (' . $t['project_name'] . ') ' . $label . ($t['last_error'] && $t['status'] !== 'REVIEW' ? ': ' . mb_substr((string) $t['last_error'], 0, 160) : '.'),
                'project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id']];
        }
        $ready = (int) ($taskCounts['READY'] ?? 0);
        if ($ready > 0 && $alive === 0) {
            $attention[] = ['kind' => 'no_worker', 'text' => "Ci sono {$ready} task pronti ma nessun worker attivo: avvia un worker dalla pagina del progetto.", 'project_id' => null];
        }

        $ai = (new MonitorService())->snapshot();
        $provider = $ai['providers'][0] ?? null;

        $setup = [
            ['id' => 'credentials', 'label' => 'Inserisci una API key', 'done' => (int) Database::fetchValue('SELECT COUNT(*) FROM provider_credentials WHERE is_active = 1') > 0, 'link' => '/providers'],
            ['id' => 'models', 'label' => 'Attiva almeno un modello', 'done' => (int) Database::fetchValue('SELECT COUNT(*) FROM provider_models WHERE is_enabled = 1') > 0, 'link' => '/providers'],
            ['id' => 'agents', 'label' => 'Aggiungi gli agenti predefiniti', 'done' => (int) Database::fetchValue('SELECT COUNT(*) FROM agents') > 0, 'link' => '/agents'],
            ['id' => 'project', 'label' => 'Crea il primo progetto', 'done' => (int) Database::fetchValue('SELECT COUNT(*) FROM projects') > 0, 'link' => '/projects'],
            ['id' => 'worker', 'label' => 'Avvia un worker (o il motore dal browser)', 'done' => $alive > 0 || (int) Database::fetchValue("SELECT COUNT(*) FROM worker_status WHERE name = 'browser' AND last_heartbeat_at > DATE_SUB(NOW(3), INTERVAL 60 SECOND)") > 0, 'link' => '/projects'],
        ];

        return [
            'projects' => ['counts' => $projectCounts, 'active' => $activeProjects],
            'agents' => ['counts' => $agentCounts, 'working' => $working],
            'tasks' => $taskCounts,
            'attention' => $attention,
            'ai' => $provider === null ? null : [
                'name' => $provider['name'], 'enabled' => $provider['enabled'], 'limits' => $provider['limits'], 'current_rpm' => $provider['current_rpm'],
                'in_flight' => $provider['in_flight'], 'queue' => $provider['queue'], 'last_24h' => $provider['last_24h'],
                'blocked_keys' => count(array_filter($provider['credentials'], static fn(array $c): bool => $c['blocked_until'] !== null && strtotime((string) $c['blocked_until'] . ' UTC') > time())),
            ],
            'workers_alive' => $alive,
            'setup' => $setup,
            'events' => array_reverse((new EventManager())->latest(14)),
            'server_time_utc' => gmdate('c'),
        ];
    }
}
