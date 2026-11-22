<?php
declare(strict_types=1);

namespace App\Agents;

use App\Core\Config;
use App\Core\HttpException;
use App\Memory\MemoryManager;
use App\Providers\AiProviderManager;
use App\Providers\ProviderRepository;

/**
 * Esegue un agente: costruisce il contesto minimo (ruolo + memoria pertinente + richiesta),
 * verifica permessi e budget, invia la richiesta REALE tramite il Provider Manager
 * e registra stato e storico. Nessuna chiamata diretta alle API.
 */
final class AgentRunner
{
    private const STALE_WORKING_SECONDS = 600;

    public function __construct(
        private readonly AgentRepository $agents = new AgentRepository(),
        private readonly ProviderRepository $providers = new ProviderRepository(),
        private readonly MemoryManager $memory = new MemoryManager(),
        private readonly AiProviderManager $ai = new AiProviderManager(),
    ) {
    }

    /**
     * Anteprima: cosa verrebbe inviato al modello, senza inviarlo.
     *
     * @return array<string,mixed>
     */
    public function preview(int $agentId, string $message, ?int $projectId = null): array
    {
        $agent = $this->load($agentId);
        $cfg = $agent['config'];
        $mem = $this->memory->retrieve($agentId, $projectId, $message, (int) $cfg['memory_top_k'], (int) $cfg['memory_char_budget']);
        $built = PromptBuilder::build($agent, $message, $mem['entries'], (string) Config::get('agents.common_prompt', ''));
        $model = $this->resolveModel($cfg);
        return [
            'system_prompt' => $built['system'],
            'estimated_input_tokens' => $built['estimated_tokens'],
            'max_output_tokens' => (int) $cfg['max_output_tokens'],
            'token_budget_task' => $cfg['token_budget_task'] !== null ? (int) $cfg['token_budget_task'] : null,
            'model' => $model['model_id'] ?? null,
            'memory' => array_map(static fn(array $m): array => ['id' => (int) $m['id'], 'scope' => $m['scope'], 'kind' => $m['kind'], 'title' => $m['title'], 'score' => $m['score'] ?? null], $mem['entries']),
            'keywords' => $mem['keywords'],
        ];
    }

    /**
     * @param array{project_id?:?int,task_id?:?int,priority?:?int,max_wait?:int,on_progress?:?callable,max_message_chars?:int} $opts
     * @return array<string,mixed>
     */
    public function run(int $agentId, string $message, array $opts = []): array
    {
        $message = trim($message);
        $maxChars = (int) ($opts['max_message_chars'] ?? 20000);
        if ($message === '' || mb_strlen($message) > $maxChars) {
            throw new HttpException(422, "Il messaggio deve avere da 1 a {$maxChars} caratteri.", 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['message' => 'Lunghezza non valida.']);
        }
        $agent = $this->load($agentId);
        if (!(int) $agent['is_active']) {
            throw new HttpException(409, 'L\'agente e\' disattivato.', 'AGENT_INACTIVE');
        }
        if (!in_array('ai.request', $agent['permissions'], true)) {
            throw new HttpException(403, 'L\'agente non ha il permesso ai.request.', 'FORBIDDEN', 'SECURITY_ERROR');
        }

        $cfg = $agent['config'];
        $model = $this->resolveModel($cfg);
        if ($model === null) {
            throw new HttpException(409, 'Nessun modello attivo: abilitane uno in Provider AI o assegnalo all\'agente.', 'NO_MODEL');
        }

        $projectId = $opts['project_id'] ?? null;
        $mem = $this->memory->retrieve($agentId, $projectId, $message, (int) $cfg['memory_top_k'], (int) $cfg['memory_char_budget']);
        $built = PromptBuilder::build($agent, $message, $mem['entries'], (string) Config::get('agents.common_prompt', ''));

        // Budget per task: se e' superato non si invia nulla (la suddivisione automatica arriva con la Fase 6).
        if ($cfg['token_budget_task'] !== null && $built['estimated_tokens'] + (int) $cfg['max_output_tokens'] > (int) $cfg['token_budget_task']) {
            throw new HttpException(422, 'Il contesto stimato (' . $built['estimated_tokens'] . ' token) piu\' l\'output massimo supera il budget per task dell\'agente (' . $cfg['token_budget_task'] . ').', 'TOKEN_BUDGET_EXCEEDED');
        }

        if (!$this->agents->claimForRun($agentId, self::STALE_WORKING_SECONDS)) {
            throw new HttpException(409, 'L\'agente sta gia\' lavorando (stato: ' . $agent['status'] . ').', 'AGENT_BUSY');
        }
        $extra = ['project_id' => $projectId, 'task_id' => $opts['task_id'] ?? null];
        $this->agents->logActivity($agentId, 'EXECUTION_STARTED', 'Richiesta: ' . mb_substr(preg_replace('/\s+/', ' ', $message), 0, 200), $extra);

        $finalStatus = 'error';
        try {
            $requestId = $this->ai->submit([
                'provider_id' => (int) $model['provider_id'], 'model_row_id' => (int) $model['id'], 'agent_id' => $agentId,
                'project_id' => $projectId, 'task_id' => $opts['task_id'] ?? null,
                'priority' => $opts['priority'] ?? (int) $agent['priority'], 'purpose' => 'agent_run',
                'max_output_tokens' => (int) $cfg['max_output_tokens'], 'temperature' => (float) $cfg['temperature'],
                'messages' => $built['messages'],
            ]);
            $r = $this->ai->processById($requestId, (int) ($opts['max_wait'] ?? 150), $opts['on_progress'] ?? null);

            if ($r['status'] === 'COMPLETED') {
                $finalStatus = 'idle';
                $this->memory->markUsed($mem['entries']);
                $note = $r['completion_status'] === 'OUTPUT_LIMIT_REACHED' ? ' (risposta troncata dal limite di output)' : '';
                $this->agents->logActivity($agentId, 'EXECUTION_COMPLETED', 'Risposta ricevuta' . $note . '.',
                    $extra + ['ai_request_id' => $requestId, 'input_tokens' => $r['input_tokens'], 'output_tokens' => $r['output_tokens']]);
            } else {
                $this->agents->logActivity($agentId, 'EXECUTION_FAILED', 'Esecuzione non completata: ' . ($r['error_code'] ?? $r['status']) . ' ' . ($r['error_message'] ?? ''), $extra + ['ai_request_id' => $requestId]);
            }
        } catch (\Throwable $e) {
            $this->agents->logActivity($agentId, 'EXECUTION_FAILED', 'Errore interno: ' . $e->getMessage(), $extra);
            throw $e;
        } finally {
            // Anche se la richiesta resta in coda (attesa troppo lunga) l'agente non resta "working".
            $this->agents->release($agentId, $finalStatus, $finalStatus === 'idle' && ($opts['task_id'] ?? null) !== null);
        }

        return [
            'request' => [
                'id' => (int) $r['id'], 'status' => $r['status'], 'completion_status' => $r['completion_status'], 'attempts' => (int) $r['attempts'],
                'exec_ms' => $r['exec_ms'] !== null ? (int) $r['exec_ms'] : null, 'wait_ms' => (int) $r['wait_ms'],
                'input_tokens' => $r['input_tokens'], 'output_tokens' => $r['output_tokens'], 'text' => $r['response_text'],
                'error_code' => $r['error_code'], 'error_message' => $r['error_message'],
            ],
            'agent_status' => $finalStatus,
            'estimated_input_tokens' => $built['estimated_tokens'],
            'model' => $model['model_id'],
            'memory_used' => array_map(static fn(array $m): array => ['id' => (int) $m['id'], 'title' => $m['title']], $mem['entries']),
        ];
    }

    /**
     * Caratteri di contesto che il modello dell'agente puo' leggere (stima prudente: 3 caratteri per token,
     * al netto dell'output massimo e di un margine per prompt di sistema e memoria). Null se la finestra non e' nota.
     */
    public function inputCharBudget(int $agentId): ?int
    {
        $agent = $this->agents->full($agentId);
        if ($agent === null) {
            return null;
        }
        $model = $this->resolveModel($agent['config']);
        if ($model === null || $model['context_window'] === null) {
            return null;
        }
        $tokens = (int) $model['context_window'] - (int) $agent['config']['max_output_tokens'] - 2500;
        return max(4000, (int) ($tokens * 3));
    }

    /** @return array<string,mixed> */
    private function load(int $agentId): array
    {
        return $this->agents->full($agentId) ?? throw new HttpException(404, 'Agente non trovato.', 'NOT_FOUND');
    }

    /** Modello esplicito se attivo; altrimenti uno attivo con lo scopo preferito; altrimenti il primo attivo. @return array<string,mixed>|null */
    private function resolveModel(array $cfg): ?array
    {
        $pid = (int) ($cfg['provider_id'] ?? 0);
        if ($cfg['model_row_id'] !== null) {
            $m = $this->providers->model((int) $cfg['model_row_id']);
            if ($m !== null && (int) $m['is_enabled'] === 1) {
                return $m;
            }
        }
        $enabled = array_values(array_filter($this->providers->models($pid), static fn(array $m): bool => (int) $m['is_enabled'] === 1));
        foreach ($enabled as $m) {
            if ($m['purpose'] === ($cfg['preferred_purpose'] ?? 'general')) {
                return $m;
            }
        }
        return $enabled[0] ?? null;
    }
}
