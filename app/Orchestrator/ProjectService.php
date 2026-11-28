<?php
declare(strict_types=1);

namespace App\Orchestrator;

use App\Agents\AgentRunner;
use App\Communication\CommunicationManager;
use App\Core\Database;
use App\Core\HttpException;
use App\TaskEngine\TaskRepository;

/** Ciclo di vita dei progetti: creazione, approvazione, pausa/ripresa, annullamento, avanzamento, chat con il PM. */
final class ProjectService
{
    private const TERMINAL = ['COMPLETED', 'CANCELLED'];

    public function __construct(
        private readonly TaskRepository $tasks = new TaskRepository(),
        private readonly CommunicationManager $comm = new CommunicationManager(),
        private readonly EventManager $events = new EventManager(),
    ) {
    }

    public function create(string $name, string $brief, int $userId): int
    {
        $name = trim($name);
        $brief = trim($brief);
        $e = [];
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            $e['name'] = 'Da 3 a 120 caratteri.';
        }
        if (mb_strlen($brief) < 20 || mb_strlen($brief) > 20000) {
            $e['brief'] = 'Descrivi cosa vuoi realizzare (da 20 a 20000 caratteri).';
        }
        if ($e !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $e);
        }
        $workflow = new WorkflowEngine();
        $workflow->agentForRole('project_manager'); // fallisce subito con un messaggio chiaro se mancano gli agenti

        $id = Database::transaction(function () use ($name, $brief, $userId, $workflow): int {
            $id = Database::insert("INSERT INTO projects (name, brief, status, phase, owner_user_id) VALUES (?, ?, 'PLANNING', 'analysis', ?)", [$name, $brief, $userId]);
            $workflow->bootstrap($id);
            return $id;
        });
        $pm = $workflow->agentForRole('project_manager');
        $this->comm->send(['type' => 'TASK_UPDATE', 'sender' => ['type' => 'user', 'user_id' => $userId], 'recipient' => ['type' => 'agent', 'agent_id' => $pm['id']],
            'project_id' => $id, 'visibility' => 'user', 'priority' => 1, 'content' => "Nuova richiesta di progetto: {$name}\n\n{$brief}"]);
        $this->events->emit('PROJECT_CREATED', "Progetto creato: {$name}", ['project_id' => $id]);
        return $id;
    }

    public function approve(int $id, int $userId): void
    {
        $p = $this->get($id);
        if ($p['status'] !== 'AWAITING_APPROVAL') {
            throw new HttpException(409, 'Il progetto non e\' in attesa di approvazione.', 'INVALID_STATE');
        }
        Database::execute("UPDATE projects SET status = 'RUNNING' WHERE id = ?", [$id]);
        (new \App\Notifications\NotificationManager())->markRead(['project_id' => $id, 'types' => ['APPROVAL_PLAN']]);
        $pm = (new WorkflowEngine())->agentForRole('project_manager');
        $this->comm->send(['type' => 'APPROVAL', 'sender' => ['type' => 'user', 'user_id' => $userId], 'recipient' => ['type' => 'agent', 'agent_id' => $pm['id']],
            'project_id' => $id, 'visibility' => 'user', 'content' => 'Piano approvato: avvia l\'esecuzione.']);
        $this->events->emit('PROJECT_APPROVED', 'Piano approvato: esecuzione avviata.', ['project_id' => $id]);
    }

    /** Riapre un progetto concluso o annullato per aggiungere o rieseguire lavoro. */
    public function reopen(int $id): void
    {
        $p = $this->get($id);
        if (!in_array($p['status'], ['COMPLETED', 'CANCELLED'], true)) {
            throw new HttpException(409, 'Il progetto non e\' concluso o annullato.', 'INVALID_STATE');
        }
        Database::execute("UPDATE projects SET status = 'RUNNING', completed_at = NULL, paused_from = NULL WHERE id = ?", [$id]);
        $this->events->emit('PROJECT_REOPENED', 'Progetto riaperto: ' . $p['name'], ['project_id' => $id]);
    }

    public function pause(int $id): void
    {
        $p = $this->get($id);
        if (!in_array($p['status'], ['PLANNING', 'AWAITING_APPROVAL', 'RUNNING'], true)) {
            throw new HttpException(409, 'Il progetto non puo\' essere messo in pausa in questo stato.', 'INVALID_STATE');
        }
        Database::execute("UPDATE projects SET status = 'PAUSED', paused_from = ? WHERE id = ?", [$p['status'], $id]);
        $this->events->emit('PROJECT_PAUSED', 'Progetto in pausa: i task in corso terminano, nessun nuovo task parte.', ['project_id' => $id]);
    }

    public function resume(int $id): void
    {
        $p = $this->get($id);
        if ($p['status'] !== 'PAUSED') {
            throw new HttpException(409, 'Il progetto non e\' in pausa.', 'INVALID_STATE');
        }
        $to = in_array($p['paused_from'], ['PLANNING', 'AWAITING_APPROVAL', 'RUNNING'], true) ? $p['paused_from'] : 'RUNNING';
        Database::execute('UPDATE projects SET status = ?, paused_from = NULL WHERE id = ?', [$to, $id]);
        $this->events->emit('PROJECT_RESUMED', 'Progetto ripreso.', ['project_id' => $id]);
    }

    public function cancel(int $id): void
    {
        $p = $this->get($id);
        if (in_array($p['status'], self::TERMINAL, true)) {
            throw new HttpException(409, 'Il progetto e\' gia\' terminato.', 'INVALID_STATE');
        }
        Database::transaction(function () use ($id): void {
            Database::execute("UPDATE projects SET status = 'CANCELLED', completed_at = UTC_TIMESTAMP() WHERE id = ?", [$id]);
            Database::execute("UPDATE tasks SET status = 'CANCELLED' WHERE project_id = ? AND status IN ('PENDING','READY','QUEUED','WAITING','BLOCKED','REVIEW')", [$id]);
        });
        $this->events->emit('PROJECT_CANCELLED', 'Progetto annullato. I task in corso terminano ma il loro risultato non ha seguito.', ['project_id' => $id]);
    }

    /**
     * Elimina il progetto con task, dipendenze, tentativi, risultati, comunicazioni e avvisi (a cascata) e la sua
     * memoria di progetto. Lo storico dei consumi di token resta (senza il collegamento al progetto).
     */
    public function delete(int $id): string
    {
        $p = $this->get($id);
        $running = (int) Database::fetchValue("SELECT COUNT(*) FROM tasks WHERE project_id = ? AND status = 'RUNNING'", [$id]);
        if ($running > 0) {
            throw new HttpException(409, "Ci sono {$running} task in esecuzione: annulla il progetto, attendi che terminino e poi eliminalo.", 'PROJECT_BUSY');
        }
        Database::transaction(function () use ($id): void {
            Database::execute('DELETE FROM system_events WHERE project_id = ?', [$id]);
            Database::execute("DELETE FROM memory_entries WHERE scope = 'project' AND scope_id = ?", [$id]);
            Database::execute('DELETE FROM projects WHERE id = ?', [$id]);
        });
        (new \App\Workspace\WorkspaceManager())->destroyProject($id);
        \App\Core\Logger::warning('Progetto eliminato', ['project_name' => $p['name'], 'project_ref' => $id], 'projects', 'SECURITY_ERROR');
        $this->events->emit('PROJECT_DELETED', 'Progetto eliminato: ' . $p['name']);
        return (string) $p['name'];
    }

    /** Aggiorna fase corrente e rileva il completamento (tutti i task non annullati COMPLETED). */
    public function refreshState(int $id): void
    {
        $p = $this->get($id);
        if (in_array($p['status'], self::TERMINAL, true)) {
            return;
        }
        $phase = (new WorkflowEngine())->currentPhase($id);
        if ($phase !== $p['phase']) {
            Database::execute('UPDATE projects SET phase = ? WHERE id = ?', [$phase, $id]);
        }
        $c = $this->tasks->counts($id);
        $active = array_sum($c) - ($c['CANCELLED'] ?? 0);
        if ($p['status'] === 'RUNNING' && $active > 0 && ($c['COMPLETED'] ?? 0) === $active) {
            Database::execute("UPDATE projects SET status = 'COMPLETED', phase = 'delivery', completed_at = UTC_TIMESTAMP() WHERE id = ?", [$id]);
            $pm = (new WorkflowEngine())->agentForRole('project_manager');
            $this->comm->send(['type' => 'COMPLETION_REPORT', 'sender' => ['type' => 'agent', 'agent_id' => $pm['id']], 'recipient' => ['type' => 'user'],
                'project_id' => $id, 'visibility' => 'user', 'priority' => 1,
                'content' => "Progetto completato: {$active} task terminati. Trovi i risultati di ogni task nella scheda del progetto; la validazione finale e' nell'ultimo task di consegna."]);
            $this->events->emit('PROJECT_COMPLETED', 'Progetto completato.', ['project_id' => $id]);
        }
    }

    /** @return array<string,mixed> */
    public function get(int $id): array
    {
        return Database::fetchOne('SELECT * FROM projects WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Progetto non trovato.', 'NOT_FOUND');
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        $rows = Database::fetchAll(
            'SELECT p.id, p.name, p.status, p.phase, p.created_at, p.completed_at,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status <> \'CANCELLED\') AS tasks_total,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = \'COMPLETED\') AS tasks_done,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status IN (\'FAILED\',\'BLOCKED\')) AS tasks_attention
             FROM projects p ORDER BY p.id DESC LIMIT 100'
        );
        return $rows;
    }

    /** @return array<string,mixed> */
    public function detail(int $id): array
    {
        $p = $this->get($id);
        $tasks = $this->tasks->listForProject($id);
        $c = $this->tasks->counts($id);
        $active = array_sum($c) - ($c['CANCELLED'] ?? 0);
        return [
            'project' => $p, 'tasks' => $tasks, 'counts' => $c,
            'progress' => $active > 0 ? round(($c['COMPLETED'] ?? 0) / $active * 100) : 0,
            'attention' => ($c['FAILED'] ?? 0) + ($c['BLOCKED'] ?? 0),
        ];
    }

    /**
     * Chat dell'utente con il Project Manager. La risposta e' testo: non modifica il piano
     * (per cambiarlo si usano le azioni sul progetto). Le note dell'utente entrano nel contesto dei task successivi.
     *
     * @return array<string,mixed>
     */
    public function chat(int $id, int $userId, string $message): array
    {
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 5000) {
            throw new HttpException(422, 'Il messaggio deve avere da 1 a 5000 caratteri.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['message' => 'Lunghezza non valida.']);
        }
        $p = $this->get($id);
        $pm = (new WorkflowEngine())->agentForRole('project_manager');
        $userMsg = $this->comm->send(['type' => 'QUESTION', 'sender' => ['type' => 'user', 'user_id' => $userId], 'recipient' => ['type' => 'agent', 'agent_id' => $pm['id']],
            'project_id' => $id, 'visibility' => 'user', 'priority' => 1, 'content' => $message]);

        $c = $this->tasks->counts($id);
        $taskLines = [];
        foreach (array_slice($this->tasks->listForProject($id), 0, 60) as $t) {
            $taskLines[] = "#{$t['number']} {$t['title']} [{$t['phase']}] - {$t['agent_name']} - {$t['status']}" . ($t['last_error'] && in_array($t['status'], ['BLOCKED', 'FAILED', 'READY'], true) ? ' (' . mb_substr((string) $t['last_error'], 0, 220) . ')' : '')
                . ($t['depends_on'] ? ' - dipende da ' . implode(',', array_map(static fn($x): string => '#' . $x, $t['depends_on'])) : '');
        }
        $recent = Database::fetchAll(
            "SELECT m.sender_type, m.content FROM agent_messages m WHERE m.project_id = ? AND m.visibility = 'user' AND m.message_type IN ('QUESTION','ANSWER') AND m.id < ? ORDER BY m.id DESC LIMIT 6",
            [$id, $userMsg]
        );
        $history = implode("\n", array_map(static fn(array $m): string => ($m['sender_type'] === 'user' ? 'Utente: ' : 'PM: ') . mb_substr((string) $m['content'], 0, 500), array_reverse($recent)));
        $prompt = "# Conversazione con l'utente sul progetto \"{$p['name']}\"\n\n## Richiesta originale\n" . mb_substr((string) $p['brief'], 0, 3000)
            . "\n\n## Stato\nStato: {$p['status']}, fase: {$p['phase']}. Task per stato: " . json_encode($c)
            . "\n\n## Elenco dei task (stato reale letto dal sistema)\n" . ($taskLines === [] ? '(nessun task)' : implode("\n", $taskLines))
            . ($p['plan_summary'] ? "\nSintesi del piano: " . $p['plan_summary'] : '')
            . ($history !== '' ? "\n\n## Conversazione recente\n{$history}" : '')
            . "\n\n## Nuovo messaggio dell'utente\n{$message}\n\n## Istruzioni\nRispondi all'utente in modo diretto. Se manca un'informazione per procedere, fai UNA domanda mirata. Usa l'elenco dei task qui sopra per rispondere con dati reali: non chiedere all'utente informazioni che puoi leggere li'. Non puoi eseguire azioni ne' contattare altri agenti da questa chat: se serve un intervento indica quale pulsante usare nella scheda del progetto (Riprova, Annulla, Riassegna, Aggiungi task a mano, Approva). Non dire mai di aver modificato il piano o i task.";

        session_write_close();
        $r = (new AgentRunner())->run($pm['id'], $prompt, ['project_id' => $id, 'priority' => 1]);
        $text = (string) ($r['request']['text'] ?? '');
        if ($r['request']['status'] === 'COMPLETED' && $text !== '') {
            $this->comm->send(['type' => 'ANSWER', 'sender' => ['type' => 'agent', 'agent_id' => $pm['id']], 'recipient' => ['type' => 'user'],
                'project_id' => $id, 'visibility' => 'user', 'parent_id' => $userMsg, 'priority' => 1, 'content' => $text]);
        }
        return $r;
    }
}
