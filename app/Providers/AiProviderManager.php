<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Logger;
use App\RateLimiter\RateLimiter;
use App\RateLimiter\RequestQueue;

/**
 * UNICO ingresso verso i provider AI. Gli agenti non chiamano mai le API direttamente:
 * mettono una richiesta in coda (submit) e la richiesta viene eseguita rispettando
 * priorita', Rate Limiter condiviso, retry con backoff e classificazione degli errori.
 */
final class AiProviderManager
{
    public function __construct(
        private readonly RequestQueue $queue = new RequestQueue(),
        private readonly RateLimiter $limiter = new RateLimiter(),
        private readonly ProviderRepository $repo = new ProviderRepository(),
        private readonly OpenAiCompatibleClient $client = new OpenAiCompatibleClient(),
    ) {
    }

    /** @param array<string,mixed> $spec vedi RequestQueue::enqueue */
    public function submit(array $spec): int
    {
        return $this->queue->enqueue($spec);
    }

    /**
     * Esegue UNA richiesta fino al termine (o fino a $maxWaitSeconds), attendendo slot e backoff.
     * Pensato per chiamate sincrone (test, azioni dell'utente). I worker della Fase 4 useranno runNext().
     *
     * @return array<string,mixed> riga ai_requests aggiornata
     */
    public function processById(int $id, int $maxWaitSeconds = 60, ?callable $onProgress = null): array
    {
        $deadline = microtime(true) + $maxWaitSeconds;
        $worker = 'inline-' . getmypid();
        while (true) {
            $req = $this->queue->claim($worker, $id);
            if ($req !== null) {
                $this->execute($req, $onProgress);
            }
            $cur = $this->queue->find($id);
            if ($cur === null) {
                throw new \RuntimeException("Richiesta {$id} inesistente.");
            }
            if (in_array($cur['status'], ['COMPLETED', 'FAILED', 'CANCELLED'], true)) {
                return $cur;
            }
            $waitMs = max(100, $this->queue->msUntilReady($id));
            if (microtime(true) + $waitMs / 1000 > $deadline) {
                return $cur; // ancora in coda: il chiamante decide cosa fare
            }
            // Attesa a fette da 5 s: anche aspettando backoff o slot il battito di vita continua.
            $left = $waitMs;
            while ($left > 0) {
                $slice = min($left, 5000);
                usleep($slice * 1000);
                $left -= $slice;
                if ($onProgress !== null) {
                    $onProgress();
                }
            }
        }
    }

    /** Prende ed esegue la prossima richiesta pronta. Restituisce null se la coda e' vuota. @return array<string,mixed>|null */
    public function runNext(string $workerId): ?array
    {
        $req = $this->queue->claim($workerId);
        if ($req === null) {
            return null;
        }
        $this->execute($req);
        return $this->queue->find((int) $req['id']);
    }

    /** @param array<string,mixed> $req richiesta gia' in stato RUNNING (claimed) */
    private function execute(array $req, ?callable $onProgress = null): void
    {
        $id = (int) $req['id'];
        $provider = $this->repo->provider((int) $req['provider_id']);
        $model = $req['model_row_id'] !== null ? $this->repo->model((int) $req['model_row_id']) : null;

        if ($provider === null || (int) $provider['is_enabled'] !== 1) {
            $this->fail($req, 'API_ERROR', 'PROVIDER_DISABLED', 'Provider assente o disabilitato.');
            return;
        }
        if ($model === null) {
            $this->fail($req, 'API_ERROR', 'NO_MODEL', 'Nessun modello assegnato alla richiesta.');
            return;
        }
        if ((int) $model['is_enabled'] !== 1) {
            $this->fail($req, 'API_ERROR', 'MODEL_DISABLED', 'Il modello assegnato e\' disabilitato.');
            return;
        }

        // Limiti di token del modello (se noti): non si spreca una chiamata destinata a fallire.
        $maxOut = (int) $req['max_output_tokens'];
        if ($model['max_output_tokens'] !== null) {
            $maxOut = min($maxOut, (int) $model['max_output_tokens']);
        }
        if ($model['context_window'] !== null && (int) $req['estimated_input_tokens'] + $maxOut > (int) $model['context_window']) {
            $this->fail($req, 'API_ERROR', 'INPUT_TOKEN_LIMIT',
                'Input stimato (' . $req['estimated_input_tokens'] . ') + output (' . $maxOut . ') superano la finestra di contesto (' . $model['context_window'] . '). Riduci il contesto o suddividi il task.');
            return;
        }

        $cred = $this->repo->pickCredential((int) $provider['id']);
        if ($cred === null) {
            $ms = $this->repo->msUntilCredentialAvailable((int) $provider['id']);
            if ($ms === null) {
                $this->fail($req, 'API_ERROR', 'NO_CREDENTIALS', 'Nessuna API key attiva per questo provider.');
            } else {
                $this->defer($req, $ms, 'all_credentials_blocked', (int) $provider['id'], null);
            }
            return;
        }

        $slot = $this->limiter->acquire($provider, $cred, $model, $id);
        if (!$slot['granted']) {
            $this->defer($req, $slot['wait_ms'], $slot['reason'], (int) $provider['id'], (int) $cred['id']);
            return;
        }

        try {
            $apiKey = Crypto::decrypt((string) $cred['api_key_encrypted']);
        } catch (\Throwable $e) {
            $this->limiter->release($slot['slot_id']);
            $this->fail($req, 'SECURITY_ERROR', 'DECRYPT_FAILED', 'Impossibile decifrare l\'API key: reinseriscila nelle impostazioni.');
            return;
        }

        $attemptNo = (int) $req['attempts'] + 1;
        $attemptId = Database::insert(
            'INSERT INTO ai_request_attempts (request_id, attempt_no, credential_id) VALUES (?, ?, ?)',
            [$id, $attemptNo, (int) $cred['id']]
        );
        Database::execute('UPDATE ai_requests SET attempts = ?, credential_id = ? WHERE id = ?', [$attemptNo, (int) $cred['id'], $id]);

        try {
            $messages = json_decode((string) $req['messages'], true, 512, JSON_THROW_ON_ERROR);
            $ai = (array) Config::get('ai');
            $stream = ($ai['stream'] ?? true) === true && $maxOut > (int) ($ai['stream_min_output_tokens'] ?? 256);
            $opts = [
                'max_tokens' => $maxOut,
                'temperature' => $req['temperature'] !== null ? (float) $req['temperature'] : null,
                'timeout' => (int) $provider['request_timeout_s'],
                'max_total' => (int) ($ai['max_total_seconds'] ?? 1200),
                'stream' => $stream,
            ];
            if ($onProgress !== null) {
                $opts['onTick'] = $onProgress;
                if ($stream) {
                    $opts['onDelta'] = static function (string $delta) use ($onProgress): void {
                        $onProgress();
                    };
                }
            }
            $result = $this->client->chat((string) $provider['base_url'], $apiKey, (string) $model['model_id'], $messages, $opts);
        } catch (\Throwable $e) {
            $result = new ProviderResult(false, 0, '', null, 'PROVIDER_ERROR', 0, 0, 'TASK_ERROR', 'CLIENT_EXCEPTION', $e->getMessage(), false);
            Logger::exception($e, 'ai_provider', 'API_ERROR', ['task_id' => $req['task_id'], 'agent_id' => $req['agent_id']]);
        } finally {
            $this->limiter->release($slot['slot_id']);
        }

        Database::execute(
            'UPDATE ai_request_attempts SET finished_at = NOW(3), http_status = ?, error_category = ?, error_code = ?, error_message = ?, retry_after_s = ?, duration_ms = ?, input_tokens = ?, output_tokens = ? WHERE id = ?',
            [$result->httpStatus ?: null, $result->errorCategory, $result->errorCode, $result->errorMessage === null ? null : mb_substr($result->errorMessage, 0, 500),
                $result->retryAfter, $result->durationMs, $result->inputTokens, $result->outputTokens, $attemptId]
        );
        $this->repo->touchCredential((int) $cred['id'], $result->ok ? null : ($result->errorCode . ': ' . $result->errorMessage));

        if ($result->ok) {
            $this->complete($req, $result);
            return;
        }
        $this->handleFailure($req, $provider, $cred, $result, $attemptNo);
    }

    /** @param array<string,mixed> $req @param array<string,mixed> $provider @param array<string,mixed> $cred */
    private function handleFailure(array $req, array $provider, array $cred, ProviderResult $r, int $attemptNo): void
    {
        $delay = Backoff::delay($attemptNo, (int) $provider['retry_base_delay_s'], (int) $provider['retry_max_delay_s'], $r->retryAfter);

        if ($r->errorCategory === 'RATE_LIMIT') {
            // Il 429 aggiorna lo stato del Rate Limiter: la chiave resta ferma almeno per $delay secondi.
            $this->limiter->registerCooldown((int) $provider['id'], (int) $cred['id'], (int) $req['id'], $delay, 'HTTP 429' . ($r->retryAfter !== null ? ' (Retry-After ' . $r->retryAfter . 's)' : ''));
        }

        $maxRetries = (int) $provider['retry_max'];
        if ($r->errorCategory === 'TIMEOUT') {
            $maxRetries = min($maxRetries, (int) Config::get('ai.timeout_retry_max', 1));
        }
        if ($r->retryable && $attemptNo <= $maxRetries) {
            Database::execute(
                "UPDATE ai_requests SET status = 'QUEUED', locked_by = NULL, locked_at = NULL, not_before = DATE_ADD(NOW(3), INTERVAL ? MICROSECOND),
                        completion_status = ?, error_category = ?, error_code = ?, error_message = ?, response_text = ?, finish_reason = ?
                 WHERE id = ?",
                [(int) round($delay * 1_000_000), $r->completionStatus, $r->errorCategory, $r->errorCode, mb_substr((string) $r->errorMessage, 0, 500),
                    $r->text !== '' ? $r->text : null, $r->finishReason, (int) $req['id']]
            );
            return;
        }

        $this->fail($req, (string) $r->errorCategory, (string) $r->errorCode, (string) $r->errorMessage, $r);
    }

    /** @param array<string,mixed> $req */
    private function complete(array $req, ProviderResult $r): void
    {
        $id = (int) $req['id'];
        Database::transaction(function () use ($req, $r, $id): void {
            Database::execute(
                "UPDATE ai_requests SET status = 'COMPLETED', completion_status = ?, response_text = ?, finish_reason = ?, input_tokens = ?, output_tokens = ?,
                        exec_ms = ?, finished_at = NOW(3), locked_by = NULL, locked_at = NULL, not_before = NULL,
                        error_category = NULL, error_code = NULL, error_message = NULL
                 WHERE id = ?",
                [$r->completionStatus, $r->text, $r->finishReason, $r->inputTokens, $r->outputTokens, $r->durationMs, $id]
            );
            Database::execute(
                'INSERT INTO ai_usage (request_id, provider_id, model_row_id, agent_id, project_id, task_id, estimated_input_tokens, input_tokens, output_tokens)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $req['provider_id'], $req['model_row_id'], $req['agent_id'], $req['project_id'], $req['task_id'], $req['estimated_input_tokens'], $r->inputTokens, $r->outputTokens]
            );
        });
    }

    /** @param array<string,mixed> $req */
    private function fail(array $req, string $category, string $code, string $message, ?ProviderResult $r = null): void
    {
        $id = (int) $req['id'];
        Database::execute(
            "UPDATE ai_requests SET status = 'FAILED', completion_status = ?, error_category = ?, error_code = ?, error_message = ?, response_text = COALESCE(?, response_text),
                    exec_ms = ?, finished_at = NOW(3), locked_by = NULL, locked_at = NULL, not_before = NULL WHERE id = ?",
            [$r?->completionStatus ?? 'PROVIDER_ERROR', $category, $code, mb_substr($message, 0, 500),
                ($r !== null && $r->text !== '') ? $r->text : null, $r?->durationMs, $id]
        );
        // Dopo i tentativi massimi l'errore e' registrato; la notifica al Project Manager arriva con la Fase 4 (eventi/comunicazioni).
        Logger::error("Richiesta AI #{$id} fallita: {$code} - {$message}", [
            'request_id' => $id, 'attempts' => $req['attempts'], 'task_id' => $req['task_id'], 'agent_id' => $req['agent_id'], 'project_id' => $req['project_id'],
        ], 'ai_provider', $category);
    }

    /** @param array<string,mixed> $req */
    private function defer(array $req, int $waitMs, string $reason, int $providerId, ?int $credentialId): void
    {
        $waitMs = max(100, $waitMs);
        Database::execute(
            "UPDATE ai_requests SET status = 'QUEUED', locked_by = NULL, locked_at = NULL, wait_ms = wait_ms + ?,
                    not_before = DATE_ADD(NOW(3), INTERVAL ? MICROSECOND) WHERE id = ?",
            [$waitMs, $waitMs * 1000, (int) $req['id']]
        );
        $this->limiter->event($providerId, $credentialId, (int) $req['id'], 'DEFERRED', $waitMs, $reason);
    }
}
