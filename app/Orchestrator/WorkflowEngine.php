<?php
declare(strict_types=1);

namespace App\Orchestrator;

use App\Agents\AgentRepository;
use App\Communication\CommunicationManager;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\TaskEngine\PlanParser;
use App\TaskEngine\ReviewVerdict;
use App\TaskEngine\TaskRepository;

/**
 * Workflow standard a 12 fasi: task iniziali (analisi, progettazione, pianificazione),
 * applicazione del piano del Project Manager, ciclo revisione -> correzioni -> nuova revisione.
 * Le fasi non si saltano senza una motivazione registrata (vedi PlanParser).
 */
final class WorkflowEngine
{
    public function __construct(
        private readonly TaskRepository $tasks = new TaskRepository(),
        private readonly AgentRepository $agents = new AgentRepository(),
        private readonly CommunicationManager $comm = new CommunicationManager(),
        private readonly EventManager $events = new EventManager(),
    ) {
    }

    /** @return array{id:int,name:string} primo agente attivo del ruolo */
    public function agentForRole(string $slug): array
    {
        $a = Database::fetchOne(
            'SELECT a.id, a.name FROM agents a JOIN agent_roles r ON r.id = a.role_id WHERE r.slug = ? AND a.is_active = 1 ORDER BY a.id LIMIT 1',
            [$slug]
        );
        if ($a === null) {
            throw new HttpException(409, "Nessun agente attivo con ruolo \"{$slug}\": apri Agenti e premi \"Aggiungi agenti predefiniti\" oppure attiva un agente.", 'MISSING_AGENT');
        }
        return ['id' => (int) $a['id'], 'name' => (string) $a['name']];
    }

    /** Crea i tre task iniziali: analisi -> progettazione -> pianificazione. */
    public function bootstrap(int $projectId): void
    {
        $pm = $this->agentForRole('project_manager');
        $prev = null;
        foreach ((array) Config::get('workflow.bootstrap') as $phase => $def) {
            $agent = $this->agentForRole($def['role']);
            $id = $this->tasks->create([
                'project_id' => $projectId, 'title' => $def['title'], 'description' => $def['description'], 'phase' => $phase,
                'agent_id' => $agent['id'], 'priority' => $def['priority'], 'max_attempts' => (int) Config::get('workflow.task_max_attempts', 3),
            ], $prev !== null ? [$prev] : []);
            $this->announce($projectId, $id, $pm['id'], $agent['id'], $def['title']);
            $prev = $id;
        }
    }

    /**
     * Trasforma il piano del PM in task. Lancia PlanException se il piano non e' valido.
     * Chiamare dentro una transazione.
     *
     * @param array<string,mixed> $project
     * @param array<string,mixed> $planningTask
     * @return array{created:int,skipped:list<array<string,string>>}
     */
    public function applyPlan(array $project, array $planningTask, string $text): array
    {
        $pid = (int) $project['id'];
        $roles = [];
        foreach (Database::fetchAll('SELECT r.slug, MIN(a.id) AS agent_id FROM agent_roles r JOIN agents a ON a.role_id = r.id WHERE a.is_active = 1 GROUP BY r.slug') as $r) {
            $roles[$r['slug']] = (int) $r['agent_id'];
        }
        $plan = PlanParser::parse($text, array_keys($roles), (array) Config::get('workflow.plan_phases'), (array) Config::get('workflow.required_phases'));
        $pm = $this->agentForRole('project_manager');
        $max = (int) Config::get('workflow.task_max_attempts', 3);

        $ids = [];
        foreach ($plan['tasks'] as $t) {
            $ids[$t['key']] = $this->tasks->create([
                'project_id' => $pid, 'title' => $t['title'], 'description' => $t['description'], 'phase' => $t['phase'],
                'agent_id' => $roles[$t['role']], 'priority' => $t['priority'], 'needs_approval' => $t['needs_approval'], 'max_attempts' => $max,
            ]);
        }
        $hasDependents = [];
        foreach ($plan['tasks'] as $t) {
            foreach ($t['depends_on'] as $d) {
                $this->tasks->addDependency($pid, $ids[$t['key']], $ids[$d]);
                $hasDependents[$d] = true;
            }
        }

        // Consegna: se il piano non la prevede, la aggiunge il motore (il PM valida i criteri di accettazione).
        $created = count($ids);
        if (!in_array('delivery', array_column($plan['tasks'], 'phase'), true)) {
            $def = (array) Config::get('workflow.delivery_task');
            $sinks = array_values(array_map(static fn(string $k): int => $ids[$k], array_filter(array_keys($ids), static fn(string $k): bool => !isset($hasDependents[$k]))));
            $sinks[] = (int) $planningTask['id'];
            $ids['__delivery'] = $this->tasks->create([
                'project_id' => $pid, 'title' => $def['title'], 'description' => $def['description'], 'phase' => 'delivery',
                'agent_id' => $pm['id'], 'priority' => $def['priority'], 'max_attempts' => $max,
            ], $sinks);
            $created++;
        }

        foreach ($ids as $key => $tid) {
            $t = $this->tasks->find($tid);
            $this->announce($pid, $tid, $pm['id'], (int) $t['agent_id'], (string) $t['title']);
        }
        foreach ($plan['skipped'] as $s) {
            $this->events->emit('PHASE_SKIPPED', 'Fase "' . $s['phase'] . '" saltata: ' . $s['reason'], ['project_id' => $pid]);
        }

        Database::execute(
            "UPDATE projects SET plan_summary = ?, status = 'AWAITING_APPROVAL', phase = 'planning' WHERE id = ? AND status IN ('PLANNING','AWAITING_APPROVAL')",
            [$plan['summary'], $pid]
        );
        $this->comm->send([
            'type' => 'APPROVAL_REQUEST', 'sender' => ['type' => 'agent', 'agent_id' => $pm['id']], 'recipient' => ['type' => 'user'],
            'project_id' => $pid, 'task_id' => (int) $planningTask['id'], 'visibility' => 'user', 'priority' => 1,
            'content' => "Il piano e' pronto ({$created} task). Sintesi: {$plan['summary']}\nApprova il piano per avviare l'esecuzione.",
        ]);
        $this->events->emit('PLAN_READY', "Piano pronto: {$created} task in attesa di approvazione.", ['project_id' => $pid, 'task_id' => (int) $planningTask['id']]);
        return ['created' => $created, 'skipped' => $plan['skipped']];
    }

    /**
     * Crea i task di una richiesta di modifica approvata. I nuovi task possono dipendere da task esistenti ("#N").
     * Chiamare dentro una transazione.
     *
     * @param array<string,mixed> $project
     * @param array<string,mixed> $plan piano normalizzato da PlanParser
     * @return int numero di task creati
     */
    public function applyChange(array $project, array $plan): int
    {
        $pid = (int) $project['id'];
        $roles = [];
        foreach (Database::fetchAll('SELECT r.slug, MIN(a.id) AS agent_id FROM agent_roles r JOIN agents a ON a.role_id = r.id WHERE a.is_active = 1 GROUP BY r.slug') as $r) {
            $roles[$r['slug']] = (int) $r['agent_id'];
        }
        $pm = $this->agentForRole('project_manager');
        $max = (int) Config::get('workflow.task_max_attempts', 3);
        $ids = [];
        foreach ($plan['tasks'] as $t) {
            if (!isset($roles[$t['role']])) {
                throw new HttpException(409, "Nessun agente attivo con ruolo \"{$t['role']}\": attivalo in Agenti e riprova.", 'MISSING_AGENT');
            }
            $ids[$t['key']] = $this->tasks->create([
                'project_id' => $pid, 'title' => $t['title'], 'description' => $t['description'], 'phase' => $t['phase'],
                'agent_id' => $roles[$t['role']], 'priority' => $t['priority'], 'needs_approval' => $t['needs_approval'], 'max_attempts' => $max,
            ]);
        }
        foreach ($plan['tasks'] as $t) {
            foreach ($t['depends_on'] as $d) {
                $this->tasks->addDependency($pid, $ids[$t['key']], $ids[$d]);
            }
            foreach ($t['depends_existing'] ?? [] as $num) {
                $dep = $this->tasks->findByNumber($pid, (int) $num);
                if ($dep === null) {
                    throw new HttpException(409, "Il task #{$num} non esiste piu' nel progetto.", 'NOT_FOUND');
                }
                $this->tasks->addDependency($pid, $ids[$t['key']], (int) $dep['id']);
            }
        }
        foreach ($ids as $tid) {
            $row = $this->tasks->find($tid);
            $this->announce($pid, $tid, $pm['id'], (int) $row['agent_id'], (string) $row['title']);
        }
        return count($ids);
    }

    /**
     * Esito di un task di revisione. In caso di "MODIFICHE RICHIESTE" crea un task di correzione per lo
     * sviluppatore e una nuova revisione, fino a max_review_rounds. Chiamare dentro una transazione,
     * PRIMA di segnare la revisione come COMPLETED.
     *
     * @param array<string,mixed> $review
     * @return 'APPROVED'|'CHANGES'|'EXHAUSTED'|'UNKNOWN'
     */
    public function reviewLoop(array $review, string $text, bool $force = false): string
    {
        $verdict = ReviewVerdict::parse($text);
        if ($verdict === 'APPROVED') {
            return 'APPROVED';
        }
        $rid = (int) $review['id'];
        if ($verdict === null) {
            $this->tasks->addLog($rid, 'warning', 'Esito della revisione non riconoscibile (manca "ESITO: ..."): nessun ciclo di correzione avviato.');
            return 'UNKNOWN';
        }

        $targets = array_values(array_filter($this->tasks->dependencies($rid), static fn(array $d): bool => in_array($d['phase'], ['development', 'fixes'], true)));
        if ($targets === []) {
            $this->tasks->addLog($rid, 'warning', 'La revisione chiede modifiche ma non dipende da task di sviluppo: nessuna correzione assegnabile.');
            return 'UNKNOWN';
        }
        // Un revisore che chiede "modifiche" senza alcun rilievo bloccante sta solo elencando riserve: non si blocca il lavoro.
        if (!$force && ReviewVerdict::blockingCount($text) === 0) {
            $this->tasks->addLog($rid, 'info', 'Esito "modifiche richieste" senza rilievi bloccanti: la revisione e\' considerata approvata con riserve.');
            return 'APPROVED';
        }
        $dev = $targets[0];
        $origin = $dev['parent_task_id'] !== null ? (int) $dev['parent_task_id'] : (int) $dev['id'];
        $rounds = (int) Database::fetchValue("SELECT COUNT(*) FROM tasks WHERE parent_task_id = ? AND phase = 'fixes'", [$origin]);
        if (!$force && $rounds >= (int) Config::get('workflow.max_review_rounds', 3)) {
            return 'EXHAUSTED';
        }

        $pid = (int) $review['project_id'];
        $pm = $this->agentForRole('project_manager');
        // Al programmatore vanno i rilievi BLOCCANTI; gli altri sono facoltativi (evita che ogni giro cresca di portata).
        $blocking = ReviewVerdict::blockingSection($text);
        $excerpt = $blocking !== null && $blocking !== ''
            ? "RILIEVI BLOCCANTI (da correggere):\n" . mb_substr($blocking, 0, 3000) . "\n\nGli altri rilievi della revisione (importanti/minori) sono facoltativi: correggili solo se banali e senza rischio, senza cambiare altro."
            : mb_substr(trim($text), 0, 3500);
        $max = (int) Config::get('workflow.task_max_attempts', 3);
        $originTask = $this->tasks->find($origin);
        $baseTitle = (string) ($originTask['title'] ?? $dev['title']);
        $reviewLabel = $this->tasks->label($rid);

        // IMPORTANTE: i task in attesa di questa revisione vanno letti PRIMA di creare le nuove attivita'.
        // Dopo la creazione l'elenco includerebbe anche il task di correzione (che dipende dalla revisione):
        // collegarlo alla nuova revisione, che a sua volta dipende da lui, creerebbe un ciclo.
        $waiting = $this->tasks->dependents($rid);

        $fix = $this->tasks->create([
            'project_id' => $pid, 'parent_task_id' => $origin, 'phase' => 'fixes', 'agent_id' => (int) $dev['agent_id'], 'priority' => 3, 'max_attempts' => $max,
            'title' => 'Correzioni dopo revisione: ' . $baseTitle,
            'description' => "Applica le correzioni richieste dalla revisione del task {$reviewLabel}. Rilievi del revisore:\n\n{$excerpt}\n\nRiconsegna il risultato completo e corretto del task \"{$baseTitle}\".",
        ], [$rid]);
        $newReview = $this->tasks->create([
            'project_id' => $pid, 'parent_task_id' => $origin, 'phase' => 'review', 'agent_id' => (int) $review['agent_id'], 'priority' => (int) $review['priority'], 'max_attempts' => $max,
            'title' => 'Nuova revisione: ' . $baseTitle, 'description' => "Verifica che le correzioni richieste nella revisione precedente (task {$reviewLabel}) siano state applicate e che non siano emersi nuovi problemi.",
        ], [$fix]);

        // Chi aspettava la revisione ora aspetta anche quella nuova.
        foreach ($waiting as $d) {
            if (!in_array($d['status'], ['PENDING', 'READY'], true)) {
                continue;
            }
            $this->tasks->addDependency($pid, (int) $d['id'], $newReview);
            if ($d['status'] === 'READY') {
                $this->tasks->update((int) $d['id'], ['status' => 'PENDING']);
            }
        }

        $this->comm->send([
            'type' => 'CODE_REVIEW', 'sender' => ['type' => 'agent', 'agent_id' => (int) $review['agent_id']], 'recipient' => ['type' => 'agent', 'agent_id' => (int) $dev['agent_id']],
            'project_id' => $pid, 'task_id' => $fix, 'priority' => 3, 'content' => $excerpt,
        ]);
        $this->announce($pid, $fix, $pm['id'], (int) $dev['agent_id'], 'Correzioni dopo revisione: ' . $baseTitle);
        $this->events->emit('REVIEW_CHANGES_REQUESTED', 'Revisione del task ' . $reviewLabel . ': modifiche richieste (ciclo ' . ($rounds + 1) . ').', ['project_id' => $pid, 'task_id' => $rid]);
        return 'CHANGES';
    }

    public function announce(int $projectId, int $taskId, int $fromAgent, int $toAgent, string $title): void
    {
        $label = $this->tasks->label($taskId);
        $this->comm->send([
            'type' => 'TASK_ASSIGNMENT', 'sender' => ['type' => 'agent', 'agent_id' => $fromAgent], 'recipient' => ['type' => 'agent', 'agent_id' => $toAgent],
            'project_id' => $projectId, 'task_id' => $taskId, 'content' => "Nuovo task {$label}: {$title}",
        ]);
        $this->events->emit('TASK_CREATED', "Task {$label} creato: {$title}", ['project_id' => $projectId, 'task_id' => $taskId, 'agent_id' => $toAgent]);
    }

    /** Fase corrente = la prima, nell'ordine del workflow, con task non terminati. */
    public function currentPhase(int $projectId): string
    {
        $open = array_column(Database::fetchAll(
            "SELECT DISTINCT phase FROM tasks WHERE project_id = ? AND status NOT IN ('COMPLETED','CANCELLED')",
            [$projectId]
        ), 'phase');
        foreach (array_keys((array) Config::get('workflow.phases')) as $ph) {
            if (in_array($ph, $open, true)) {
                return $ph;
            }
        }
        return Database::fetchValue('SELECT COUNT(*) FROM tasks WHERE project_id = ?', [$projectId]) > 0 ? 'delivery' : 'reception';
    }
}
