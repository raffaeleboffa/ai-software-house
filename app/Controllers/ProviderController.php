<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Crypto;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Providers\AiProviderManager;
use App\Providers\OpenAiCompatibleClient;
use App\Providers\ProviderRepository;
use App\RateLimiter\RequestQueue;

final class ProviderController
{
    private ProviderRepository $repo;

    public function __construct()
    {
        $this->repo = new ProviderRepository();
    }

    public function index(Request $request, array $params): Response
    {
        $out = [];
        foreach ($this->repo->providers() as $p) {
            $pid = (int) $p['id'];
            $p['operating_threshold'] = max(1, (int) $p['rpm_limit'] - (int) $p['safety_buffer']);
            $out[] = ['provider' => $p, 'credentials' => $this->repo->credentials($pid), 'models' => $this->repo->models($pid)];
        }
        return Response::json(['providers' => $out]);
    }

    public function updateProvider(Request $request, array $params): Response
    {
        $id = (int) $params['id'];
        $cur = $this->repo->provider($id) ?? throw new HttpException(404, 'Provider non trovato.', 'NOT_FOUND');
        $in = $request->json();
        $merged = $in + $cur;

        $rules = [
            'rpm_limit' => [1, 10000], 'safety_buffer' => [0, 9999], 'window_seconds' => [10, 600], 'max_concurrency' => [1, 32],
            'retry_max' => [0, 10], 'retry_base_delay_s' => [1, 300], 'retry_max_delay_s' => [1, 3600], 'request_timeout_s' => [5, 600],
        ];
        $errors = [];
        $clean = [];
        foreach ($rules as $k => [$min, $max]) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            if (!is_int($in[$k]) && !(is_string($in[$k]) && ctype_digit($in[$k]))) {
                $errors[$k] = 'Deve essere un numero intero.';
            } elseif ((int) $in[$k] < $min || (int) $in[$k] > $max) {
                $errors[$k] = "Valore ammesso: {$min}-{$max}.";
            } else {
                $clean[$k] = (int) $in[$k];
            }
        }
        if (array_key_exists('is_enabled', $in)) {
            $clean['is_enabled'] = (bool) $in['is_enabled'];
        }
        $m = $clean + array_map('intval', array_intersect_key($merged, $rules));
        if (!isset($errors['safety_buffer']) && $m['safety_buffer'] >= $m['rpm_limit']) {
            $errors['safety_buffer'] = 'Il buffer deve essere inferiore al limite RPM.';
        }
        if (!isset($errors['retry_max_delay_s']) && $m['retry_max_delay_s'] < $m['retry_base_delay_s']) {
            $errors['retry_max_delay_s'] = 'Il ritardo massimo non puo\' essere inferiore a quello iniziale.';
        }
        if ($errors !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $errors);
        }
        $this->repo->updateProvider($id, $clean);
        Logger::info('Impostazioni provider aggiornate', ['provider_id' => $id, 'changes' => $clean, 'user_id' => $request->attributes['user']['id']], 'providers', 'SECURITY_ERROR');
        return Response::json(['ok' => true]);
    }

    public function addCredential(Request $request, array $params): Response
    {
        $pid = (int) $params['id'];
        $this->repo->provider($pid) ?? throw new HttpException(404, 'Provider non trovato.', 'NOT_FOUND');
        $in = $request->json();
        $label = is_string($in['label'] ?? null) ? trim($in['label']) : '';
        $key = is_string($in['api_key'] ?? null) ? trim($in['api_key']) : '';
        $rpm = $in['rpm_limit'] ?? null;

        $errors = [];
        if ($label === '' || mb_strlen($label) > 100) {
            $errors['label'] = 'Obbligatorio (max 100 caratteri).';
        }
        if (strlen($key) < 16 || strlen($key) > 512 || preg_match('/\s/', $key)) {
            $errors['api_key'] = 'API key non valida.';
        }
        if ($rpm !== null && $rpm !== '' && (!is_numeric($rpm) || (int) $rpm < 1 || (int) $rpm > 10000)) {
            $errors['rpm_limit'] = 'Valore ammesso: 1-10000.';
        }
        if ($errors !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $errors);
        }
        try {
            $id = $this->repo->addCredential($pid, $label, $key, ($rpm === null || $rpm === '') ? null : (int) $rpm, (int) $request->attributes['user']['id']);
        } catch (\RuntimeException $e) {
            throw new HttpException(500, $e->getMessage(), 'CRYPTO_UNAVAILABLE', 'SECURITY_ERROR');
        }
        Logger::info('API key aggiunta', ['provider_id' => $pid, 'credential_id' => $id, 'user_id' => $request->attributes['user']['id']], 'providers', 'SECURITY_ERROR');
        return Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function updateCredential(Request $request, array $params): Response
    {
        $id = (int) $params['id'];
        $this->repo->credentialFull($id) ?? throw new HttpException(404, 'Credenziale non trovata.', 'NOT_FOUND');
        $in = $request->json();
        $d = [];
        if (isset($in['label']) && is_string($in['label']) && trim($in['label']) !== '' && mb_strlen($in['label']) <= 100) {
            $d['label'] = trim($in['label']);
        }
        if (array_key_exists('is_active', $in)) {
            $d['is_active'] = (bool) $in['is_active'];
        }
        if (array_key_exists('rpm_limit', $in)) {
            if ($in['rpm_limit'] === null || $in['rpm_limit'] === '') {
                $d['rpm_limit'] = null;
            } elseif (is_numeric($in['rpm_limit']) && (int) $in['rpm_limit'] >= 1 && (int) $in['rpm_limit'] <= 10000) {
                $d['rpm_limit'] = (int) $in['rpm_limit'];
            } else {
                throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['rpm_limit' => 'Valore ammesso: 1-10000.']);
            }
        }
        if (($in['clear_block'] ?? false) === true) {
            $d['clear_block'] = true;
        }
        $this->repo->updateCredential($id, $d);
        return Response::json(['ok' => true]);
    }

    public function deleteCredential(Request $request, array $params): Response
    {
        $id = (int) $params['id'];
        if (!$this->repo->deleteCredential($id)) {
            throw new HttpException(404, 'Credenziale non trovata.', 'NOT_FOUND');
        }
        Logger::warning('API key eliminata', ['credential_id' => $id, 'user_id' => $request->attributes['user']['id']], 'providers', 'SECURITY_ERROR');
        return Response::json(['ok' => true]);
    }

    public function syncModels(Request $request, array $params): Response
    {
        $pid = (int) $params['id'];
        $provider = $this->repo->provider($pid) ?? throw new HttpException(404, 'Provider non trovato.', 'NOT_FOUND');
        $cred = $this->repo->pickCredential($pid);
        if ($cred === null) {
            throw new HttpException(409, 'Serve almeno una API key attiva e non bloccata.', 'NO_CREDENTIALS');
        }
        session_write_close();
        try {
            $key = Crypto::decrypt((string) $cred['api_key_encrypted']);
        } catch (\Throwable $e) {
            throw new HttpException(500, $e->getMessage(), 'DECRYPT_FAILED', 'SECURITY_ERROR');
        }
        // Elencare i modelli e' una chiamata di servizio (GET /models), non una richiesta agente: non entra nella coda AI.
        $r = (new OpenAiCompatibleClient())->listModels((string) $provider['base_url'], $key);
        if (!$r['ok']) {
            throw new HttpException(502, 'Elenco modelli non riuscito: ' . $r['error'], (string) $r['code'], 'API_ERROR');
        }
        $new = $this->repo->upsertModels($pid, $r['models']);
        return Response::json(['ok' => true, 'found' => count($r['models']), 'new' => $new]);
    }

    public function updateModel(Request $request, array $params): Response
    {
        $id = (int) $params['id'];
        $this->repo->model($id) ?? throw new HttpException(404, 'Modello non trovato.', 'NOT_FOUND');
        $in = $request->json();
        $d = [];
        $errors = [];
        if (array_key_exists('is_enabled', $in)) {
            $d['is_enabled'] = (bool) $in['is_enabled'];
        }
        if (isset($in['display_name'])) {
            $d['display_name'] = is_string($in['display_name']) && mb_strlen($in['display_name']) <= 190 ? trim($in['display_name']) : null;
        }
        if (isset($in['purpose'])) {
            if (in_array($in['purpose'], ['general', 'code', 'reasoning', 'fast'], true)) {
                $d['purpose'] = $in['purpose'];
            } else {
                $errors['purpose'] = 'Valori: general, code, reasoning, fast.';
            }
        }
        foreach (['context_window' => [256, 10_000_000], 'max_output_tokens' => [1, 1_000_000], 'rpm_limit' => [1, 10000]] as $k => [$min, $max]) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            if ($in[$k] === null || $in[$k] === '') {
                $d[$k] = null;
            } elseif (is_numeric($in[$k]) && (int) $in[$k] >= $min && (int) $in[$k] <= $max) {
                $d[$k] = (int) $in[$k];
            } else {
                $errors[$k] = "Valore ammesso: {$min}-{$max}.";
            }
        }
        if ($errors !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $errors);
        }
        $this->repo->updateModel($id, $d);
        return Response::json(['ok' => true]);
    }

    /** Richiesta REALE al provider, passando da coda, Rate Limiter e Provider Manager. */
    public function test(Request $request, array $params): Response
    {
        $pid = (int) $params['id'];
        $this->repo->provider($pid) ?? throw new HttpException(404, 'Provider non trovato.', 'NOT_FOUND');
        $in = $request->json();
        $model = isset($in['model_row_id']) ? $this->repo->model((int) $in['model_row_id']) : $this->repo->firstEnabledModel($pid);
        if ($model === null || (int) $model['provider_id'] !== $pid) {
            throw new HttpException(409, 'Abilita almeno un modello (sezione Modelli) prima del test.', 'NO_MODEL');
        }
        $prompt = is_string($in['prompt'] ?? null) && trim($in['prompt']) !== '' ? mb_substr(trim($in['prompt']), 0, 2000) : 'Rispondi con una sola frase: sei operativo?';

        session_write_close();
        @set_time_limit(180);
        $mgr = new AiProviderManager();
        $id = $mgr->submit([
            'provider_id' => $pid, 'model_row_id' => (int) $model['id'], 'priority' => RequestQueue::P_PROJECT_MANAGER,
            'purpose' => 'connection_test', 'max_output_tokens' => 128,
            'messages' => [['role' => 'user', 'content' => $prompt]],
        ]);
        $r = $mgr->processById($id, 150);

        return Response::json(['request' => [
            'id' => (int) $r['id'], 'status' => $r['status'], 'completion_status' => $r['completion_status'], 'attempts' => (int) $r['attempts'],
            'exec_ms' => $r['exec_ms'] !== null ? (int) $r['exec_ms'] : null, 'wait_ms' => (int) $r['wait_ms'],
            'input_tokens' => $r['input_tokens'], 'output_tokens' => $r['output_tokens'], 'text' => $r['response_text'],
            'error_code' => $r['error_code'], 'error_message' => $r['error_message'],
        ]]);
    }
}
