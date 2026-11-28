<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Agents\AgentRepository;
use App\Communication\CommunicationManager;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Orchestrator\EventManager;
use App\Orchestrator\ProjectService;
use App\TaskEngine\TaskRepository;

final class TaskController
{
    private TaskRepository $tasks;

    public function __construct()
    {
        $this->tasks = new TaskRepository();
    }

    /** @return array<string,mixed> */
    private function task(array $params): array
    {
        return $this->tasks->find((int) $params['id']) ?? throw new HttpException(404, 'Task non trovato.', 'NOT_FOUND');
    }

    private static function uid(Request $r): int
    {
        return (int) $r->attributes['user']['id'];
    }

    public function show(Request $request, array $params): Response
    {
        $t = $this->task($params);
        return Response::json([
            'task' => $t, 'depends_on' => $this->tasks->dependencies((int) $t['id']), 'dependents' => $this->tasks->dependents((int) $t['id']),
            'results' => $this->tasks->results((int) $t['id']), 'attempts' => $this->tasks->attempts((int) $t['id']), 'logs' => $this->tasks->logs((int) $t['id']),
        ]);
    }

    /** Task aggiunto a mano dall'utente (intervento manuale). */
    public function create(Request $request, array $params): Response
    {
        $in = $request->json();
        $pid = (int) ($in['project_id'] ?? 0);
        $project = (new ProjectService())->get($pid);
        if ($project['status'] === 'CANCELLED') {
            throw new HttpException(409, 'Il progetto e\' annullato: riaprilo prima di aggiungere task.', 'INVALID_STATE');
        }
        $e = [];
        $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
        $desc = is_string($in['description'] ?? null) ? trim($in['description']) : '';
        if (mb_strlen($title) < 3 || mb_strlen($title) > 190) {
            $e['title'] = 'Da 3 a 190 caratteri.';
        }
        if (mb_strlen($desc) < 10 || mb_strlen($desc) > 8000) {
            $e['description'] = 'Da 10 a 8000 caratteri.';
        }
        $agent = (new AgentRepository())->full((int) ($in['agent_id'] ?? 0));
        if ($agent === null || !(int) $agent['is_active']) {
            $e['agent_id'] = 'Agente inesistente o non attivo.';
        }
        $phase = $in['phase'] ?? 'development';
        if (!is_string($phase) || !isset(((array) Config::get('workflow.phases'))[$phase])) {
            $e['phase'] = 'Fase sconosciuta.';
        }
        $prio = $in['priority'] ?? 4;
        if (!is_numeric($prio) || (int) $prio < 1 || (int) $prio > 6) {
            $e['priority'] = 'Da 1 a 6.';
        }
        $deps = [];
        foreach ((array) ($in['depends_on'] ?? []) as $d) {
            // Si indicano i numeri dei task del progetto (#1, #2...), non gli id interni.
            $dt = is_numeric($d) ? $this->tasks->findByNumber($pid, (int) $d) : null;
            if ($dt === null) {
                $e['depends_on'] = 'Nel progetto non esiste un task con il numero indicato.';
                break;
            }
            $deps[] = (int) $dt['id'];
        }
        if ($e !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $e);
        }
        if ($project['status'] === 'COMPLETED') {
            (new ProjectService())->reopen($pid); // un task nuovo riapre il progetto concluso
        }
        $id = $this->tasks->create([
            'project_id' => $pid, 'title' => $title, 'description' => $desc, 'phase' => $phase, 'agent_id' => (int) $agent['id'], 'priority' => (int) $prio,
            'needs_approval' => ($in['needs_approval'] ?? false) === true, 'max_attempts' => (int) Config::get('workflow.task_max_attempts', 3),
        ], $deps);
        $num = (int) ($this->tasks->find($id)['number'] ?? 0);
        (new CommunicationManager())->send(['type' => 'TASK_ASSIGNMENT', 'sender' => ['type' => 'user', 'user_id' => self::uid($request)], 'recipient' => ['type' => 'agent', 'agent_id' => (int) $agent['id']],
            'project_id' => $pid, 'task_id' => $id, 'content' => "Task #{$num} assegnato dall'utente: {$title}"]);
        (new EventManager())->emit('TASK_CREATED', "Task #{$num} creato manualmente: {$title}", ['project_id' => $pid, 'task_id' => $id, 'agent_id' => (int) $agent['id']]);
        return Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function retry(Request $request, array $params): Response
    {
        $t = $this->task($params);
        if (!in_array($t['status'], ['FAILED', 'BLOCKED'], true)) {
            throw new HttpException(409, 'Solo i task falliti o bloccati si possono riprovare.', 'INVALID_STATE');
        }
        $this->tasks->update((int) $t['id'], ['status' => 'READY', 'attempts' => 0, 'last_error' => null, 'not_before' => null]);
        (new \App\Notifications\NotificationManager())->markRead(['task_id' => (int) $t['id'], 'types' => ['TASK_FAILED', 'TASK_BLOCKED']]);
        $this->tasks->addLog((int) $t['id'], 'info', 'Riprovato dall\'utente.');
        (new EventManager())->emit('TASK_RETRY', "Task #{$t['number']} rimesso in coda dall'utente.", ['project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id']]);
        return Response::json(['ok' => true]);
    }

    public function cancel(Request $request, array $params): Response
    {
        $t = $this->task($params);
        if (in_array($t['status'], ['RUNNING', 'COMPLETED', 'CANCELLED'], true)) {
            throw new HttpException(409, 'Il task non e\' annullabile in questo stato.', 'INVALID_STATE');
        }
        $this->tasks->update((int) $t['id'], ['status' => 'CANCELLED']);
        (new EventManager())->emit('TASK_CANCELLED', "Task #{$t['number']} annullato.", ['project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id']]);
        (new ProjectService())->refreshState((int) $t['project_id']);
        return Response::json(['ok' => true]);
    }

    /** Riassegnazione e cambio di priorita'. */
    public function update(Request $request, array $params): Response
    {
        $t = $this->task($params);
        if (in_array($t['status'], ['RUNNING', 'COMPLETED', 'CANCELLED'], true)) {
            throw new HttpException(409, 'Il task non e\' modificabile in questo stato.', 'INVALID_STATE');
        }
        $in = $request->json();
        $f = [];
        if (isset($in['agent_id'])) {
            $a = (new AgentRepository())->full((int) $in['agent_id']);
            if ($a === null || !(int) $a['is_active']) {
                throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['agent_id' => 'Agente inesistente o non attivo.']);
            }
            $f['agent_id'] = (int) $a['id'];
        }
        if (isset($in['priority'])) {
            if (!is_numeric($in['priority']) || (int) $in['priority'] < 1 || (int) $in['priority'] > 6) {
                throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['priority' => 'Da 1 a 6.']);
            }
            $f['priority'] = (int) $in['priority'];
        }
        $this->tasks->update((int) $t['id'], $f);
        if (isset($f['agent_id'])) {
            (new EventManager())->emit('TASK_REASSIGNED', "Task #{$t['number']} riassegnato.", ['project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id'], 'agent_id' => $f['agent_id']]);
        }
        return Response::json(['ok' => true]);
    }

    public function approve(Request $request, array $params): Response
    {
        $t = $this->task($params);
        if ($t['status'] !== 'REVIEW') {
            throw new HttpException(409, 'Il task non e\' in attesa di approvazione.', 'INVALID_STATE');
        }
        $this->tasks->update((int) $t['id'], ['status' => 'COMPLETED', 'completed_at' => 'NOW']);
        (new \App\Notifications\NotificationManager())->markRead(['task_id' => (int) $t['id'], 'types' => ['APPROVAL_TASK']]);
        (new CommunicationManager())->send(['type' => 'APPROVAL', 'sender' => ['type' => 'user', 'user_id' => self::uid($request)], 'recipient' => ['type' => 'agent', 'agent_id' => (int) $t['agent_id']],
            'project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id'], 'content' => 'Risultato approvato.']);
        (new EventManager())->emit('TASK_COMPLETED', "Task #{$t['number']} approvato dall'utente.", ['project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id']]);
        (new ProjectService())->refreshState((int) $t['project_id']);
        return Response::json(['ok' => true]);
    }

    public function reject(Request $request, array $params): Response
    {
        $t = $this->task($params);
        if ($t['status'] !== 'REVIEW') {
            throw new HttpException(409, 'Il task non e\' in attesa di approvazione.', 'INVALID_STATE');
        }
        $fb = is_string($request->json()['feedback'] ?? null) ? trim($request->json()['feedback']) : '';
        if (mb_strlen($fb) < 5) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['feedback' => 'Spiega cosa va corretto (almeno 5 caratteri).']);
        }
        (new \App\Notifications\NotificationManager())->markRead(['task_id' => (int) $t['id'], 'types' => ['APPROVAL_TASK']]);
        Database::execute("UPDATE tasks SET description = CONCAT(description, ?), status = 'READY', attempts = 0, last_error = NULL, not_before = NULL, completed_at = NULL WHERE id = ?",
            ["\n\n[Feedback dell'utente alla consegna precedente]: " . mb_substr($fb, 0, 2000), (int) $t['id']]);
        (new CommunicationManager())->send(['type' => 'REJECTION', 'sender' => ['type' => 'user', 'user_id' => self::uid($request)], 'recipient' => ['type' => 'agent', 'agent_id' => (int) $t['agent_id']],
            'project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id'], 'priority' => 2, 'content' => $fb]);
        (new EventManager())->emit('TASK_REJECTED', "Task #{$t['number']} respinto: rifacimento in coda.", ['project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id']]);
        return Response::json(['ok' => true]);
    }

    /** Revisione bloccata (cicli esauriti): la si accetta comunque, con le riserve scritte nel risultato. */
    public function accept(Request $request, array $params): Response
    {
        $t = $this->task($params);
        if ($t['phase'] !== 'review' || !in_array($t['status'], ['BLOCKED', 'FAILED'], true) || $this->tasks->lastResult((int) $t['id']) === null) {
            throw new HttpException(409, 'Si possono accettare solo revisioni bloccate o fallite che hanno gia\' un risultato.', 'INVALID_STATE');
        }
        $this->tasks->update((int) $t['id'], ['status' => 'COMPLETED', 'completed_at' => 'NOW', 'last_error' => null, 'locked_by' => null, 'locked_at' => null]);
        $this->tasks->addLog((int) $t['id'], 'info', 'Revisione accettata dall\'utente con riserve: i rilievi restano nel risultato.');
        (new \App\Notifications\NotificationManager())->markRead(['task_id' => (int) $t['id'], 'types' => ['TASK_FAILED', 'TASK_BLOCKED']]);
        (new CommunicationManager())->send(['type' => 'APPROVAL', 'sender' => ['type' => 'user', 'user_id' => self::uid($request)], 'recipient' => ['type' => 'agent', 'agent_id' => (int) $t['agent_id']],
            'project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id'], 'content' => 'Revisione accettata con riserve.']);
        (new EventManager())->emit('TASK_COMPLETED', "Task #{$t['number']} accettato dall'utente con riserve.", ['project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id']]);
        (new ProjectService())->refreshState((int) $t['project_id']);
        return Response::json(['ok' => true]);
    }

    /** Revisione bloccata: avvia comunque un altro ciclo correzione -> nuova revisione. */
    public function extendReview(Request $request, array $params): Response
    {
        $t = $this->task($params);
        $res = $this->tasks->lastResult((int) $t['id']);
        if ($t['phase'] !== 'review' || $t['status'] !== 'BLOCKED' || $res === null) {
            throw new HttpException(409, 'Si puo\' estendere solo una revisione bloccata che ha un risultato.', 'INVALID_STATE');
        }
        $outcome = Database::transaction(function () use ($t, $res): string {
            $o = (new \App\Orchestrator\WorkflowEngine())->reviewLoop($t, (string) $res['content'], true);
            if ($o === 'CHANGES') {
                $this->tasks->update((int) $t['id'], ['status' => 'COMPLETED', 'completed_at' => 'NOW', 'last_error' => null, 'locked_by' => null, 'locked_at' => null]);
            }
            return $o;
        });
        if ($outcome !== 'CHANGES') {
            throw new HttpException(409, 'Impossibile avviare un altro ciclo: l\'esito della revisione non richiede correzioni assegnabili (' . $outcome . ').', 'INVALID_STATE');
        }
        (new \App\Notifications\NotificationManager())->markRead(['task_id' => (int) $t['id'], 'types' => ['TASK_FAILED', 'TASK_BLOCKED']]);
        return Response::json(['ok' => true]);
    }

    /** Riesegue un task COMPLETATO (es. consegnato senza file o con un risultato inutilizzabile). */
    public function rerun(Request $request, array $params): Response
    {
        $t = $this->task($params);
        $project = (new ProjectService())->get((int) $t['project_id']);
        if ($t['status'] !== 'COMPLETED' || $project['status'] === 'CANCELLED') {
            throw new HttpException(409, $project['status'] === 'CANCELLED' ? 'Il progetto e\' annullato: riaprilo prima di rieseguire task.' : 'Si possono rieseguire solo task completati.', 'INVALID_STATE');
        }
        if ($project['status'] === 'COMPLETED') {
            (new ProjectService())->reopen((int) $t['project_id']); // un lavoro nuovo riapre il progetto
        }
        // Resta PENDING finche' le sue dipendenze sono tutte completate (le promuove il motore): non salta l'ordine.
        $this->tasks->update((int) $t['id'], ['status' => 'PENDING', 'attempts' => 0, 'last_error' => null, 'not_before' => null, 'completed_at' => null]);
        // Chi non e' ancora partito deve aspettare il nuovo risultato.
        foreach ($this->tasks->dependents((int) $t['id']) as $d) {
            if ($d['status'] === 'READY') {
                $this->tasks->update((int) $d['id'], ['status' => 'PENDING']);
            }
        }
        $this->tasks->addLog((int) $t['id'], 'info', 'Rieseguito su richiesta dell\'utente.');
        (new EventManager())->emit('TASK_RERUN', "Task #{$t['number']} rimesso in esecuzione dall'utente.", ['project_id' => (int) $t['project_id'], 'task_id' => (int) $t['id']]);
        return Response::json(['ok' => true]);
    }

    /**
     * Rielabora il risultato salvato di un task di pianificazione (o un piano incollato dall'utente) senza chiamare di nuovo
     * il modello. Utile quando il modello ha prodotto un JSON difettoso che il parser, ora piu' tollerante, riesce a leggere.
     */
    public function applyPlan(Request $request, array $params): Response
    {
        $t = $this->task($params);
        $project = (new ProjectService())->get((int) $t['project_id']);
        if ($t['phase'] !== 'planning' || !in_array($t['status'], ['FAILED', 'BLOCKED', 'READY'], true) || !in_array($project['status'], ['PLANNING', 'AWAITING_APPROVAL'], true)) {
            throw new HttpException(409, 'Si puo\' rielaborare solo il piano di un progetto ancora in pianificazione.', 'INVALID_STATE');
        }
        $in = $request->json();
        $text = is_string($in['text'] ?? null) ? trim($in['text']) : '';
        if ($text === '') {
            $last = $this->tasks->lastResult((int) $t['id']);
            $text = $last === null ? '' : (string) $last['content'];
        }
        if ($text === '') {
            throw new HttpException(409, 'Non c\'e\' nessun risultato da rielaborare: incolla il piano in formato JSON.', 'NO_RESULT');
        }
        try {
            $r = Database::transaction(function () use ($t, $project, $text): array {
                $r = (new \App\Orchestrator\WorkflowEngine())->applyPlan($project, $t, $text);
                $this->tasks->update((int) $t['id'], ['status' => 'COMPLETED', 'completed_at' => 'NOW', 'last_error' => null, 'locked_by' => null, 'locked_at' => null]);
                return $r;
            });
        } catch (\App\TaskEngine\PlanException $e) {
            throw new HttpException(422, 'Piano non valido: ' . $e->getMessage(), 'PLAN_INVALID', 'VALIDATION_ERROR');
        }
        $this->tasks->addLog((int) $t['id'], 'info', 'Piano applicato manualmente dall\'utente (' . $r['created'] . ' task).');
        (new \App\Notifications\NotificationManager())->markRead(['task_id' => (int) $t['id'], 'types' => ['TASK_FAILED', 'TASK_BLOCKED']]);
        (new ProjectService())->refreshState((int) $t['project_id']);
        return Response::json(['ok' => true, 'created' => $r['created']]);
    }
}
