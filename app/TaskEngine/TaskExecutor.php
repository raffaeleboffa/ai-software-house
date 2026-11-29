<?php
declare(strict_types=1);

namespace App\TaskEngine;

use App\Agents\AgentRepository;
use App\Agents\AgentRunner;
use App\Communication\CommunicationManager;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Logger;
use App\Orchestrator\EventManager;
use App\Orchestrator\ProjectService;
use App\Orchestrator\WorkflowEngine;
use App\Workers\WorkerRegistry;
use App\Workspace\AgentWorkspace;
use App\Workspace\FileOpParser;

/** Esegue un task assegnato: contesto selettivo, agente reale, gestione di esito, retry e blocchi. */
final class TaskExecutor
{
    public function __construct(
        private readonly TaskRepository $tasks = new TaskRepository(),
        private readonly AgentRunner $runner = new AgentRunner(),
        private readonly WorkflowEngine $workflow = new WorkflowEngine(),
        private readonly ProjectService $projects = new ProjectService(),
        private readonly CommunicationManager $comm = new CommunicationManager(),
        private readonly EventManager $events = new EventManager(),
        private readonly AgentRepository $agents = new AgentRepository(),
    ) {
    }

    /** @param array<string,mixed> $task riga restituita da TaskScheduler::claimNext (con attempt_id) */
    public function execute(array $task, string $worker): void
    {
        $id = (int) $task['id'];
        $pid = (int) $task['project_id'];
        $n = (int) $task['number'];
        $project = Database::fetchOne('SELECT * FROM projects WHERE id = ?', [$pid]);
        if ($project === null) {
            return;
        }
        $this->events->emit('TASK_STARTED', "Task #{$n} avviato: {$task['title']}", ['project_id' => $pid, 'task_id' => $id, 'agent_id' => (int) $task['agent_id']]);

        // Mentre il modello risponde (streaming) il task rinnova il proprio lease e il worker il suo heartbeat:
        // cosi' un task lungo non viene scambiato per orfano.
        $last = 0;
        $onProgress = static function () use (&$last, $id, $worker): void {
            $now = time();
            if ($now - $last < 15) {
                return;
            }
            $last = $now;
            try {
                Database::execute("UPDATE tasks SET locked_at = NOW(3) WHERE id = ? AND status = 'RUNNING'", [$id]);
                (new WorkerRegistry())->heartbeat($worker, 'RUNNING', $id);
            } catch (\Throwable) {
            }
        };

        $runOpts = ['project_id' => $pid, 'task_id' => $id, 'priority' => (int) $task['priority'], 'max_wait' => 170, 'on_progress' => $onProgress,
            // Il contesto dei task e' gia' limitato per fase e per finestra del modello: qui serve solo un tetto di sicurezza.
            'max_message_chars' => 150000];
        try {
            $res = $this->runner->run((int) $task['agent_id'], $this->buildMessage($task, $project), $runOpts);
        } catch (HttpException $e) {
            $this->onRunnerException($task, $e);
            return;
        } catch (\Throwable $e) {
            Logger::exception($e, 'task_executor', 'TASK_ERROR', ['task_id' => $id, 'project_id' => $pid]);
            $this->failAttempt($task, 'Errore interno: ' . $e->getMessage());
            return;
        }

        $req = $res['request'];
        try {
            if ($req['status'] !== 'COMPLETED' && ($req['error_code'] ?? '') === 'EMPTY_AT_LIMIT') {
                $this->block($task, (string) $req['error_message'], (int) $req['id']);
                return;
            }
            if ($req['status'] !== 'COMPLETED') {
                $this->failAttempt($task, (string) ($req['error_code'] ?? $req['status']) . ': ' . (string) ($req['error_message'] ?? 'richiesta non completata'), (int) $req['id']);
                return;
            }
            $text = (string) $req['text'];
            $inTok = (int) $req['input_tokens'];
            $outTok = (int) $req['output_tokens'];
            $conts = 0;
            $maxCont = (int) Config::get('workflow.max_continuations', 3);

            // Se l'ultima riga e' gia' la chiusura di un blocco, la risposta e' completa anche se il provider segnala il limite.
            if ($req['completion_status'] === 'OUTPUT_LIMIT_REACHED' && self::endsWithClosedBlock($text)) {
                $req['completion_status'] = 'COMPLETED';
                $this->tasks->addLog($id, 'info', 'Il provider ha segnalato il limite di output ma il blocco file e\' gia\' chiuso: risposta considerata completa.');
            }
            // Risposta troncata dal limite di output: continuazione automatica (richieste brevi che
            // ripartono dalla coda del testo gia' scritto), poi si unisce senza duplicare.
            while ($req['completion_status'] === 'OUTPUT_LIMIT_REACHED' && $conts < $maxCont) {
                $conts++;
                $this->tasks->addLog($id, 'info', "Risposta troncata dal limite di output: continuazione automatica {$conts}/{$maxCont}.");
                try {
                    $cont = $this->runner->run((int) $task['agent_id'], $this->continuationPrompt($task, $text), $runOpts);
                } catch (HttpException $e) {
                    $this->tasks->saveResult($id, (int) $task['attempt_id'], $text, 'OUTPUT_LIMIT_REACHED', $inTok, $outTok, (int) $req['id']);
                    $this->onRunnerException($task, $e);
                    return;
                }
                $r2 = $cont['request'];
                if ($r2['status'] !== 'COMPLETED') {
                    $this->tasks->saveResult($id, (int) $task['attempt_id'], $text, 'OUTPUT_LIMIT_REACHED', $inTok, $outTok, (int) $req['id']);
                    $this->failAttempt($task, 'Continuazione non riuscita: ' . (string) ($r2['error_code'] ?? $r2['status']) . ' ' . (string) ($r2['error_message'] ?? ''), (int) $r2['id']);
                    return;
                }
                $text = self::joinContinuation($text, (string) $r2['text']);
                $inTok += (int) $r2['input_tokens'];
                $outTok += (int) $r2['output_tokens'];
                $req = $r2;
            }

            if ($req['completion_status'] === 'OUTPUT_LIMIT_REACHED') {
                // La risposta resta troncata nonostante le continuazioni automatiche: non si butta via il
                // lavoro gia' fatto. Si salvano comunque i file che l'agente aveva gia' completato e chiuso
                // (con "@@@ END") prima del punto di interruzione: solo l'ultimo blocco, quello davvero
                // tagliato a meta', non viene applicato.
                $saved = $this->savePartialFiles($task, $text);
                $this->tasks->saveResult($id, (int) $task['attempt_id'], $text, $req['completion_status'], $inTok, $outTok, (int) $req['id']);
                $note = $saved === []
                    ? ''
                    : ' Prima dell\'interruzione sono stati comunque salvati nel workspace questi file (gia\' creati, NON vanno riscritti da capo): ' . implode(', ', $saved) . '. Il prossimo tentativo deve continuare con i file mancanti.';
                $this->block($task, "Risposta ancora incompleta dopo {$conts} continuazioni automatiche: aumenta \"Output massimo\" dell'agente (Agenti) oppure suddividi il task, poi premi Riprova." . $note, (int) $req['id']);
                return;
            }

            // Workspace: letture richieste dall'agente e scritture dei file (con i permessi dell'agente).
            $agentRow = $this->agents->full((int) $task['agent_id']);
            if ($agentRow !== null && AgentWorkspace::hasAccess($agentRow['permissions'])) {
                $w = $this->workspaceStep($task, $project, $agentRow, $text, $runOpts);
                $inTok += $w['in'];
                $outTok += $w['out'];
                if ($w['error'] !== null) {
                    $this->tasks->saveResult($id, (int) $task['attempt_id'], $w['raw'], $req['completion_status'], $inTok, $outTok, (int) $req['id']);
                    $this->failAttempt($task, $w['error'], (int) $req['id']);
                    return;
                }
                $text = $w['text'];
            }
            $this->tasks->saveResult($id, (int) $task['attempt_id'], $text, $req['completion_status'], $inTok, $outTok, (int) $req['id']);
            $this->succeed($task, $project, $text, (int) $req['id']);
        } catch (\Throwable $e) {
            // Rete di sicurezza: un errore inatteso dopo la risposta del modello non deve lasciare il task
            // "in corso" (verrebbe ripreso all'infinito). Se e' ancora RUNNING lo si porta al normale ciclo di retry/fallimento.
            Logger::exception($e, 'task_executor', 'TASK_ERROR', ['task_id' => $id, 'project_id' => $pid]);
            $status = Database::fetchValue('SELECT status FROM tasks WHERE id = ?', [$id]);
            if ($status === 'RUNNING') {
                $this->failAttempt($task, 'Errore interno dopo la risposta del modello: ' . $e->getMessage(), (int) $req['id']);
            }
        }
    }

    /**
     * Se la risposta resta troncata dal limite di output anche dopo tutte le continuazioni automatiche,
     * prova comunque a salvare i blocchi FILE/PATCH gia' CHIUSI (con "@@@ END") prima del punto di
     * interruzione: il lavoro gia' fatto non va perso. Il blocco finale non chiuso (quello davvero
     * tagliato a meta') non viene mai applicato: lo riconosce FileOpParser passando responseComplete=false.
     *
     * @param array<string,mixed> $task
     * @return list<string> percorsi effettivamente salvati, da segnalare all'agente al tentativo successivo
     */
    private function savePartialFiles(array $task, string $text): array
    {
        $agentRow = $this->agents->full((int) $task['agent_id']);
        if ($agentRow === null || !AgentWorkspace::hasAccess($agentRow['permissions']) || !in_array('workspace.write', $agentRow['permissions'], true)) {
            return [];
        }
        $parsed = FileOpParser::parse($text, false);
        $ops = array_values(array_filter($parsed['ops'], static fn(array $o): bool => in_array($o['op'], ['write', 'patch'], true)));
        if ($ops === []) {
            return [];
        }
        try {
            $r = (new AgentWorkspace())->apply($task, $agentRow, $ops);
        } catch (\Throwable $e) {
            Logger::exception($e, 'task_executor', 'TASK_ERROR', ['task_id' => (int) $task['id']]);
            return [];
        }
        if ($r['applied'] === []) {
            return [];
        }
        $paths = array_map(static fn(array $a): string => $a['path'], $r['applied']);
        $this->tasks->addLog((int) $task['id'], 'info', 'File salvati nonostante la risposta troncata (il resto riprendera\' al tentativo successivo): ' . implode(', ', $paths) . '.');
        $this->events->emit('WORKSPACE_UPDATED', 'Task #' . $task['number'] . ': ' . count($r['applied']) . ' file salvati prima dell\'interruzione.',
            ['project_id' => (int) $task['project_id'], 'task_id' => (int) $task['id'], 'agent_id' => (int) $agentRow['id']]);
        return $paths;
    }

    /**
     * Gestisce l'uso del workspace da parte dell'agente: giri di lettura, poi scrittura atomica dei file.
     *
     * @param array<string,mixed> $task @param array<string,mixed> $project @param array<string,mixed> $agent @param array<string,mixed> $runOpts
     * @return array{text:string,raw:string,error:?string,in:int,out:int}
     */
    private function workspaceStep(array $task, array $project, array $agent, string $text, array $runOpts): array
    {
        $aw = new AgentWorkspace();
        $id = (int) $task['id'];
        $pid = (int) $task['project_id'];
        $wf = (array) Config::get('workflow');
        [, $total] = $wf['context_by_phase'][$task['phase']] ?? [0, (int) $wf['dependency_context_chars']];
        $budget = max(8000, (int) $total);
        $modelBudget = $this->runner->inputCharBudget((int) $agent['id']);
        if ($modelBudget !== null) {
            $budget = min($budget, max(3000, $modelBudget - 8000));
        }

        $in = 0;
        $out = 0;
        // Qui il completion_status e' sempre COMPLETED (chi chiama ha gia' gestito OUTPUT_LIMIT_REACHED prima):
        // un blocco senza "@@@ END" finale e' solo una dimenticanza del modello, non una risposta troncata.
        $parsed = FileOpParser::parse($text, true);
        foreach ($parsed['notes'] as $note) {
            $this->tasks->addLog($id, 'info', $note);
        }
        $rounds = 0;
        $maxRounds = (int) ($wf['max_tool_rounds'] ?? 3);
        $prevReadsKey = null;
        while ($parsed['reads'] !== [] && $rounds < $maxRounds) {
            $rounds++;
            $this->tasks->addLog($id, 'info', "Letture del workspace richieste dall'agente (giro {$rounds}/{$maxRounds}): " . count($parsed['reads']));
            $reads = $aw->executeReads($pid, $parsed['reads'], $agent['permissions'], $budget);

            // Se l'agente richiede ESATTAMENTE le stesse letture del giro precedente, e' bloccato in un loop:
            // non ha senso consumare un altro giro intero per la stessa domanda. Si forza subito la scrittura
            // e non si concedono altri giri di lettura dopo questo.
            $curReadsKey = self::readsSignature($parsed['reads']);
            $looping = $curReadsKey !== null && $curReadsKey === $prevReadsKey;
            $prevReadsKey = $curReadsKey;
            $isLastRound = $looping || $rounds >= $maxRounds;

            $instruction = $isLastRound
                ? ($looping
                    ? "Hai gia' richiesto esattamente queste stesse informazioni nel turno precedente: eccole di nuovo, ma NON puoi richiederle una terza volta. "
                    : "Questo e' il tuo ULTIMO turno disponibile: non puoi piu' richiedere letture. ")
                    . "Scrivi SUBITO il risultato finale del task usando i comandi `@@@ PATCH` (preferibile se modifichi un file esistente) o `@@@ FILE` per ogni file richiesto. Se non scrivi nessun file ora il task fallira'."
                : "Prosegui il task. Se ti serve altro chiedilo (da solo, senza scrivere file), altrimenti produci ora il risultato finale e le scritture sui file con il protocollo.";
            $msg = $this->buildMessage($task, $project) . "\n\n## Risultato delle tue richieste di lettura (giro {$rounds}/{$maxRounds})\n" . $reads . "\n\n" . $instruction;
            if ($isLastRound) {
                $rounds = $maxRounds; // chiude il ciclo dopo questa risposta, anche se l'agente chiede ancora di leggere
            }
            $res = $this->runner->run((int) $agent['id'], $msg, $runOpts);
            $r = $res['request'];
            $in += (int) $r['input_tokens'];
            $out += (int) $r['output_tokens'];
            if ($r['status'] !== 'COMPLETED') {
                return ['text' => $text, 'raw' => $text, 'error' => 'Richiesta dopo la lettura dei file non riuscita: ' . (string) ($r['error_code'] ?? $r['status']) . ' ' . (string) ($r['error_message'] ?? ''), 'in' => $in, 'out' => $out];
            }
            if ($r['completion_status'] === 'OUTPUT_LIMIT_REACHED') {
                return ['text' => (string) $r['text'], 'raw' => (string) $r['text'], 'error' => 'Risposta troncata dal limite di output dopo la lettura dei file: aumenta "Output massimo" dell\'agente.', 'in' => $in, 'out' => $out];
            }
            $text = (string) $r['text'];
            $parsed = FileOpParser::parse($text, true);
            foreach ($parsed['notes'] as $note) {
                $this->tasks->addLog($id, 'info', $note);
            }
        }

        if ($parsed['incomplete']) {
            return ['text' => $text, 'raw' => $text, 'error' => implode(' ', $parsed['errors']), 'in' => $in, 'out' => $out];
        }
        if ($parsed['errors'] !== []) {
            return ['text' => $text, 'raw' => $text, 'error' => 'Comandi sui file non validi: ' . implode(' | ', $parsed['errors']), 'in' => $in, 'out' => $out];
        }
        if ($parsed['ops'] === [] && in_array('workspace.write', $agent['permissions'], true) && in_array($task['phase'], ['development', 'fixes'], true)) {
            // Mai dare per completato un task di sviluppo che non ha scritto nulla.
            $head = mb_substr((string) preg_replace('/\s+/', ' ', $text), 0, 240);
            $this->tasks->addLog($id, 'warning', 'Nessun file scritto dal task di sviluppo. Inizio della risposta: ' . $head);
            return ['text' => $text, 'raw' => $text, 'error' => "Il task di sviluppo non ha prodotto nessun file: la risposta non contiene blocchi \"@@@ FILE\" o \"@@@ PATCH\" validi. Inizio della risposta ricevuta: \"{$head}\". Rispondi usando i comandi del protocollo per scrivere i file richiesti.", 'in' => $in, 'out' => $out];
        }
        if ($parsed['ops'] === []) {
            return ['text' => $parsed['stripped'] !== '' ? $parsed['stripped'] : $text, 'raw' => $text, 'error' => null, 'in' => $in, 'out' => $out];
        }

        $r = $aw->apply($task, $agent, $parsed['ops']);
        if ($r['rejected'] !== []) {
            $why = implode("\n", array_map(static fn(array $x): string => '- ' . $x['path'] . ': ' . $x['reason'], $r['rejected']));
            $this->tasks->addLog($id, 'warning', 'Operazioni sui file rifiutate (nessuna applicata): ' . mb_substr(str_replace("\n", ' ', $why), 0, 400));
            return ['text' => $text, 'raw' => $text, 'error' => "Operazioni sui file rifiutate, nessuna e' stata applicata:\n{$why}\nRifai l'intero lavoro correggendo questi problemi.", 'in' => $in, 'out' => $out];
        }
        $summary = array_map(static fn(array $a): string => '- ' . $a['op'] . ' ' . $a['path'] . ' (v' . $a['version_no'] . ', ' . $a['size'] . ' byte)', $r['applied']);
        $this->events->emit('WORKSPACE_UPDATED', 'Task #' . $task['number'] . ': ' . count($r['applied']) . ' file aggiornati nel workspace.', ['project_id' => $pid, 'task_id' => $id, 'agent_id' => (int) $agent['id']]);
        $final = trim($parsed['stripped'] . ($summary === [] ? '' : "\n\n---\nOperazioni sul workspace:\n" . implode("\n", $summary)));
        return ['text' => $final, 'raw' => $text, 'error' => null, 'in' => $in, 'out' => $out];
    }

    /** Rilievi bloccanti della revisione precedente (dietro il task di correzione da cui dipende questa nuova revisione). @param array<string,mixed> $task */
    private function previousReviewFindings(array $task): ?string
    {
        foreach ($this->tasks->dependencies((int) $task['id']) as $fix) {
            if ($fix['phase'] !== 'fixes') {
                continue;
            }
            foreach ($this->tasks->dependencies((int) $fix['id']) as $rev) {
                if ($rev['phase'] !== 'review') {
                    continue;
                }
                $r = $this->tasks->lastResult((int) $rev['id']);
                if ($r === null) {
                    continue;
                }
                $blocking = ReviewVerdict::blockingSection((string) $r['content']);
                $text = $blocking !== null && $blocking !== '' ? $blocking : mb_substr(trim((string) $r['content']), 0, 3000);
                return "## Rilievi bloccanti della revisione precedente (task #{$rev['number']}): verifica SOLO che siano stati risolti\n" . mb_substr($text, 0, 4000);
            }
        }
        return null;
    }

    /** Firma normalizzata di un elenco di letture richieste, per riconoscere quando l'agente ripete la stessa domanda. @param list<array<string,string>> $reads */
    public static function readsSignature(array $reads): ?string
    {
        if ($reads === []) {
            return null;
        }
        $norm = array_map(static fn(array $r): string => strtolower(trim((string) $r['op'])) . ':' . strtolower(trim((string) $r['arg'])), $reads);
        sort($norm);
        return implode('|', $norm);
    }

    /** Task i cui file servono a questo task: dipendenze, task d'origine e correzioni collegate. @param array<string,mixed> $task @return list<int> */
    private function relatedTaskIds(array $task): array
    {
        $ids = array_map(static fn(array $d): int => (int) $d['id'], $this->tasks->dependencies((int) $task['id']));
        if ($task['parent_task_id'] !== null) {
            $origin = (int) $task['parent_task_id'];
            $ids[] = $origin;
            foreach (Database::fetchAll('SELECT id FROM tasks WHERE parent_task_id = ?', [$origin]) as $r) {
                $ids[] = (int) $r['id'];
            }
        }
        return array_values(array_unique($ids));
    }

    /** @param array<string,mixed> $task */
    private function continuationPrompt(array $task, string $text): string
    {
        $tail = mb_substr($text, -1500);
        return "Stai completando il task #{$task['number']} \"{$task['title']}\". La tua risposta e' stata interrotta dal limite di output.\n"
            . "Ecco la parte finale gia' scritta:\n---\n{$tail}\n---\n"
            . "Continua ESATTAMENTE da dove ti sei interrotto: non ripetere nulla di quanto scritto, nessuna introduzione, nessun riepilogo. "
            . "Se l'ultima parola era incompleta riparti da quella parola. Se stavi scrivendo un blocco `@@@ FILE` o `@@@ PATCH` continua il contenuto e chiudilo con `@@@ END`: non riscrivere l'intestazione e non riaprire il blocco.";
    }

    private static function endsWithClosedBlock(string $text): bool
    {
        $lines = array_filter(array_map('rtrim', explode("\n", $text)), static fn(string $l): bool => $l !== '');
        return $lines !== [] && end($lines) === '@@@ END';
    }

    /** Unisce testo e continuazione eliminando l'eventuale ripetizione iniziale (sovrapposizione fino a 400 caratteri). */
    public static function joinContinuation(string $previous, string $next): string
    {
        if (str_starts_with($next, '@@@ ') && $previous !== '' && !str_ends_with($previous, "\n")) {
            $previous .= "\n";
        }
        $max = min(400, mb_strlen($previous), mb_strlen($next));
        for ($k = $max; $k >= 8; $k--) {
            if (mb_substr($previous, -$k) === mb_substr($next, 0, $k)) {
                return $previous . mb_substr($next, $k);
            }
        }
        return $previous . $next;
    }

    /** @param array<string,mixed> $task @param array<string,mixed> $project */
    private function succeed(array $task, array $project, string $text, int $requestId): void
    {
        $id = (int) $task['id'];
        $pid = (int) $task['project_id'];
        $n = (int) $task['number'];
        try {
            $status = Database::transaction(function () use ($task, $project, $text): string {
                $outcome = null;
                if ($project['status'] === 'CANCELLED') {
                    return 'CANCELLED';
                }
                if ($task['phase'] === 'planning') {
                    $this->workflow->applyPlan($project, $task, $text);
                } elseif ($task['phase'] === 'review') {
                    $outcome = $this->workflow->reviewLoop($task, $text);
                }
                if ($outcome === 'EXHAUSTED') {
                    return 'EXHAUSTED';
                }
                return (int) $task['needs_approval'] === 1 ? 'REVIEW' : 'COMPLETED';
            });
        } catch (PlanException $e) {
            $this->failAttempt($task, 'Piano non valido: ' . $e->getMessage(), $requestId);
            return;
        }

        if ($status === 'EXHAUSTED') {
            $this->block($task, 'La revisione continua a richiedere modifiche dopo il numero massimo di cicli: serve il tuo intervento.', $requestId);
            return;
        }
        $this->tasks->finishAttempt((int) $task['attempt_id'], 'SUCCEEDED', null, $requestId);
        $this->tasks->update($id, ['status' => $status, 'locked_by' => null, 'locked_at' => null, 'last_error' => null, 'completed_at' => $status === 'COMPLETED' ? 'NOW' : null]);

        if ($status === 'CANCELLED') {
            return; // progetto annullato mentre il task girava: il risultato resta consultabile, nessun seguito
        }
        $pm = $this->workflow->agentForRole('project_manager');
        if ($status === 'REVIEW') {
            $this->comm->send(['type' => 'APPROVAL_REQUEST', 'sender' => ['type' => 'agent', 'agent_id' => (int) $task['agent_id']], 'recipient' => ['type' => 'user'],
                'project_id' => $pid, 'task_id' => $id, 'visibility' => 'user', 'content' => "Il task #{$n} \"{$task['title']}\" attende la tua approvazione."]);
        } elseif ($status === 'COMPLETED' && (int) $task['agent_id'] !== $pm['id']) {
            $last = $this->tasks->lastResult($id);
            $this->comm->send(['type' => 'COMPLETION_REPORT', 'sender' => ['type' => 'agent', 'agent_id' => (int) $task['agent_id']], 'recipient' => ['type' => 'agent', 'agent_id' => $pm['id']],
                'project_id' => $pid, 'task_id' => $id, 'content' => "Task #{$n} completato: {$task['title']}\n" . ($last['summary'] ?? '')]);
        }
        $this->events->emit($status === 'COMPLETED' ? 'TASK_COMPLETED' : 'TASK_AWAITING_APPROVAL', "Task #{$n} " . ($status === 'COMPLETED' ? 'completato' : 'in attesa di approvazione') . ": {$task['title']}",
            ['project_id' => $pid, 'task_id' => $id, 'agent_id' => (int) $task['agent_id']]);
        $this->projects->refreshState($pid);
    }

    /** @param array<string,mixed> $task */
    private function onRunnerException(array $task, HttpException $e): void
    {
        switch ($e->errorCode) {
            case 'AGENT_BUSY':
                // Non e' un fallimento: riprova tra poco senza consumare un tentativo.
                $this->tasks->finishAttempt((int) $task['attempt_id'], 'SKIPPED', 'Agente occupato');
                $this->tasks->scheduleRetry((int) $task['id'], (int) Config::get('workflow.agent_busy_retry_seconds', 8), 'Agente occupato, nuovo tentativo a breve.', false);
                return;
            case 'NO_MODEL':
            case 'AGENT_INACTIVE':
            case 'FORBIDDEN':
            case 'TOKEN_BUDGET_EXCEEDED':
            case 'VALIDATION_FAILED':
                $this->block($task, $e->getMessage());
                return;
            default:
                $this->failAttempt($task, $e->errorCode . ': ' . $e->getMessage());
        }
    }

    /** Tentativo fallito: nuovo tentativo con attesa crescente, oppure FAILED dopo il massimo. @param array<string,mixed> $task */
    private function failAttempt(array $task, string $error, ?int $requestId = null): void
    {
        $id = (int) $task['id'];
        $pid = (int) $task['project_id'];
        $n = (int) $task['number'];
        $attempts = (int) Database::fetchValue('SELECT attempts FROM tasks WHERE id = ?', [$id]);
        $this->tasks->finishAttempt((int) $task['attempt_id'], 'FAILED', $error, $requestId);
        $this->tasks->addLog($id, 'error', "Tentativo {$attempts} fallito: {$error}");

        if ($attempts < (int) $task['max_attempts']) {
            $this->tasks->scheduleRetry($id, 30 * $attempts, $error);
            $this->events->emit('TASK_RETRY', "Task #{$n}: tentativo {$attempts} fallito, nuovo tentativo in programma.", ['project_id' => $pid, 'task_id' => $id]);
            return;
        }
        $this->tasks->update($id, ['status' => 'FAILED', 'locked_by' => null, 'locked_at' => null, 'last_error' => mb_substr($error, 0, 500)]);
        $pm = $this->workflow->agentForRole('project_manager');
        $this->comm->send(['type' => 'BLOCKER', 'sender' => ['type' => 'agent', 'agent_id' => (int) $task['agent_id']], 'recipient' => ['type' => 'agent', 'agent_id' => $pm['id']],
            'project_id' => $pid, 'task_id' => $id, 'priority' => 1, 'content' => "Task #{$n} \"{$task['title']}\" fallito dopo {$attempts} tentativi: {$error}"]);
        $this->events->emit('TASK_FAILED', "Task #{$n} fallito dopo {$attempts} tentativi: {$task['title']}", ['project_id' => $pid, 'task_id' => $id, 'agent_id' => (int) $task['agent_id']]);
        Logger::error("Task #{$n} fallito: {$error}", ['task_id' => $id, 'project_id' => $pid, 'agent_id' => (int) $task['agent_id']], 'task_executor', 'TASK_ERROR');
    }

    /** Task bloccato: serve un intervento dell'utente. @param array<string,mixed> $task */
    private function block(array $task, string $reason, ?int $requestId = null): void
    {
        $id = (int) $task['id'];
        $pid = (int) $task['project_id'];
        $n = (int) $task['number'];
        $this->tasks->finishAttempt((int) $task['attempt_id'], 'BLOCKED', $reason, $requestId);
        $this->tasks->update($id, ['status' => 'BLOCKED', 'locked_by' => null, 'locked_at' => null, 'last_error' => mb_substr($reason, 0, 500)]);
        $this->tasks->addLog($id, 'warning', 'Bloccato: ' . $reason);
        $pm = $this->workflow->agentForRole('project_manager');
        $this->comm->send(['type' => 'BLOCKER', 'sender' => ['type' => 'agent', 'agent_id' => (int) $task['agent_id']], 'recipient' => ['type' => 'agent', 'agent_id' => $pm['id']],
            'project_id' => $pid, 'task_id' => $id, 'priority' => 1, 'content' => "Task #{$n} \"{$task['title']}\" bloccato: {$reason}"]);
        $this->events->emit('TASK_BLOCKED', "Task #{$n} bloccato: {$reason}", ['project_id' => $pid, 'task_id' => $id, 'agent_id' => (int) $task['agent_id']]);
    }

    /**
     * Contesto del task: richiesta originale, note dell'utente, risultati dei task da cui dipende
     * (con limiti di caratteri), istruzioni di consegna. Non include altro.
     *
     * @param array<string,mixed> $task @param array<string,mixed> $project
     */
    public function buildMessage(array $task, array $project): string
    {
        $wf = (array) Config::get('workflow');
        $planning = $task['phase'] === 'planning';
        [$perDep, $total] = $wf['context_by_phase'][$task['phase']] ?? [(int) $wf['dependency_excerpt_chars'], (int) $wf['dependency_context_chars']];
        // Mai oltre quello che il modello assegnato puo' leggere (se la finestra di contesto e' nota).
        $modelBudget = $this->runner->inputCharBudget((int) $task['agent_id']);
        if ($modelBudget !== null) {
            $total = min($total, max(3000, $modelBudget - 8000));
            $perDep = min($perDep, $total);
        }
        $anyCut = false;

        $out = ["# Progetto: {$project['name']}", "## Richiesta originale dell'utente\n" . trim((string) $project['brief'])];

        $notes = Database::fetchAll(
            "SELECT content FROM agent_messages WHERE project_id = ? AND visibility = 'user' AND sender_type = 'user' ORDER BY id DESC LIMIT 5",
            [(int) $project['id']]
        );
        if ($notes !== []) {
            $out[] = "## Note aggiuntive dell'utente (dalla piu' recente)\n- " . implode("\n- ", array_map(static fn(array $n): string => mb_substr(trim((string) $n['content']), 0, 600), $notes));
        }
        if (!$planning && !empty($project['plan_summary'])) {
            $out[] = "## Sintesi del piano\n" . $project['plan_summary'];
        }
        $out[] = "## Il tuo compito (task #{$task['number']}, fase: {$task['phase']})\nTitolo: {$task['title']}\n\n" . trim((string) $task['description']);

        $used = 0;
        $depText = [];
        foreach ($this->tasks->dependencies((int) $task['id']) as $d) {
            $r = $this->tasks->lastResult((int) $d['id']);
            if ($r === null || $used >= $total) {
                continue;
            }
            $content = trim((string) $r['content']);
            $limit = min($perDep, $total - $used);
            $cut = mb_strlen($content) > $limit;
            $anyCut = $anyCut || $cut;
            $depText[] = "### Task #{$d['number']} - {$d['title']} (fase {$d['phase']})\n" . mb_substr($content, 0, $limit) . ($cut ? "\n[...testo troncato: il risultato completo e' nel task #{$d['number']}]" : '');
            $used += min($limit, mb_strlen($content));
        }
        if ($depText !== []) {
            $out[] = "## Risultati dei task da cui dipendi\n" . implode("\n\n", $depText);
        }

        $perms = (array) ($this->agents->full((int) $task['agent_id'])['permissions'] ?? []);
        if (AgentWorkspace::hasAccess($perms)) {
            $out[] = AgentWorkspace::protocolText($perms);
            $out[] = (new AgentWorkspace())->contextSection((int) $task['project_id'], $this->relatedTaskIds($task), in_array('workspace.read', $perms, true), max(3000, $total - $used));
        }

        if ($task['phase'] === 'review' && $task['parent_task_id'] !== null) {
            $prev = $this->previousReviewFindings($task);
            if ($prev !== null) {
                $out[] = $prev;
            }
        }
        if ($planning) {
            $roles = Database::fetchAll('SELECT DISTINCT r.slug, r.description FROM agent_roles r JOIN agents a ON a.role_id = r.id WHERE a.is_active = 1 ORDER BY r.id');
            $out[] = "## Ruoli disponibili (usa lo slug nel campo \"role\")\n" . implode("\n", array_map(static fn(array $r): string => '- ' . $r['slug'] . ': ' . $r['description'], $roles));
            $out[] = "## Fasi del workflow\n" . implode(', ', array_map(static fn(string $k, string $v): string => "{$k} ({$v})", array_keys((array) $wf['phases']), (array) $wf['phases']));
            $out[] = (string) $wf['plan_format'];
            if ((int) $task['attempts'] > 1 && !empty($task['last_error'])) {
                $out[] = "## Correzione richiesta\nIl piano precedente non e' stato accettato per questo motivo: " . $task['last_error'] . "\nProduci un piano corretto.";
            }
        } elseif ($task['phase'] === 'review') {
            $out[] = "## Formato dell'esito\n" . $wf['review_format'];
            if ($anyCut) {
                $out[] = "## ATTENZIONE: contesto incompleto\nParte del contenuto dei task precedenti e' stato troncato per i limiti di contesto del modello. Non giudicare le parti che non vedi e NON richiedere modifiche per questo motivo: elencale in \"Punti aperti - contesto incompleto\" e dai l'esito solo su cio' che hai potuto verificare.";
            }
        } elseif ($task['phase'] === 'delivery' || $task['phase'] === 'validation') {
            $out[] = "## Nota\nDocumenta solo cio' che risulta dai risultati sopra. Se un test non e' stato eseguito o un criterio non e' verificabile, dichiaralo.";
        }
        if (!$planning && (int) $task['attempts'] > 1 && !empty($task['last_error']) && !str_starts_with((string) $task['last_error'], 'Agente occupato')) {
            $out[] = "## Problema del tentativo precedente\n" . $task['last_error'] . "\nCorreggi il problema in questo nuovo tentativo.";
        }
        $out[] = "## Consegna\nRispondi con il risultato completo del task, senza introduzioni inutili. Se mancano informazioni, elencale in una sezione \"Punti aperti\".";
        return implode("\n\n", $out);
    }
}