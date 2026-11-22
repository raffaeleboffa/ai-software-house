<?php
declare(strict_types=1);

namespace App\Providers;

/**
 * Client per API compatibili OpenAI (NVIDIA NIM: https://integrate.api.nvidia.com/v1).
 * NON va usato direttamente dagli agenti: l'unico ingresso e' AiProviderManager.
 */
final class OpenAiCompatibleClient
{
    /**
     * @param list<array{role:string,content:string}> $messages
     * @param array{max_tokens?:int,temperature?:float,timeout?:int,max_total?:int,stream?:bool,onDelta?:callable,onTick?:callable} $opts
     */
    public function chat(string $baseUrl, string $apiKey, string $model, array $messages, array $opts = []): ProviderResult
    {
        $start = hrtime(true);
        $stream = (bool) ($opts['stream'] ?? false);
        $onDelta = $opts['onDelta'] ?? null;

        $payload = ['model' => $model, 'messages' => $messages, 'stream' => $stream];
        if (isset($opts['max_tokens'])) {
            $payload['max_tokens'] = (int) $opts['max_tokens'];
        }
        if (isset($opts['temperature'])) {
            $payload['temperature'] = (float) $opts['temperature'];
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        $raw = '';
        $sse = '';
        $text = '';
        $finish = null;
        $usage = null;
        $done = false;
        $status = 0;
        $headers = [];

        $ch = curl_init(rtrim($baseUrl, '/') . '/chat/completions');
        $curlOpts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
                'Accept: ' . ($stream ? 'text/event-stream' : 'application/json'),
            ],
            CURLOPT_CONNECTTIMEOUT => 15,
            // Streaming: 'timeout' = secondi massimi SENZA ricevere dati; 'max_total' = tetto assoluto.
            // Senza streaming: 'timeout' = durata totale.
            CURLOPT_TIMEOUT => $stream ? (int) ($opts['max_total'] ?? 1200) : (int) ($opts['timeout'] ?? 120),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$headers, &$status): int {
                $len = strlen($h);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                    $status = (int) $m[1];
                    $headers = [];
                } elseif (str_contains($h, ':')) {
                    [$k, $v] = explode(':', $h, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$raw, &$sse, &$text, &$finish, &$usage, &$done, &$status, $stream, $onDelta): int {
                $len = strlen($chunk);
                if (!$stream || $status !== 200) {
                    if (strlen($raw) < 8_000_000) {
                        $raw .= $chunk;
                    }
                    return $len;
                }
                $sse .= $chunk;
                while (($pos = strpos($sse, "\n")) !== false) {
                    $line = trim(substr($sse, 0, $pos));
                    $sse = substr($sse, $pos + 1);
                    if (!str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $data = trim(substr($line, 5));
                    if ($data === '[DONE]') {
                        $done = true;
                        continue;
                    }
                    $j = json_decode($data, true);
                    if (!is_array($j)) {
                        continue;
                    }
                    $delta = $j['choices'][0]['delta']['content'] ?? '';
                    if (is_string($delta) && $delta !== '') {
                        $text .= $delta;
                        if (is_callable($onDelta)) {
                            $onDelta($delta);
                        }
                    }
                    $fr = $j['choices'][0]['finish_reason'] ?? null;
                    if (is_string($fr) && $fr !== '') {
                        $finish = $fr;
                    }
                    if (isset($j['usage']) && is_array($j['usage'])) {
                        $usage = $j['usage'];
                    }
                }
                return $len;
            },
        ];
        // Battito di vita: il callback di progresso gira circa una volta al secondo anche se non arrivano dati.
        $onTick = $opts['onTick'] ?? null;
        if (is_callable($onTick)) {
            $curlOpts[CURLOPT_NOPROGRESS] = false;
            $curlOpts[CURLOPT_PROGRESSFUNCTION] = static function () use ($onTick): int {
                try {
                    $onTick();
                } catch (\Throwable) {
                }
                return 0;
            };
        }
        if ($stream) {
            $curlOpts[CURLOPT_LOW_SPEED_LIMIT] = 1;
            $curlOpts[CURLOPT_LOW_SPEED_TIME] = max(5, (int) ($opts['timeout'] ?? 300));
        }
        $ca = CaBundle::path();
        if ($ca !== null) {
            $curlOpts[CURLOPT_CAINFO] = $ca;
        }
        curl_setopt_array($ch, $curlOpts);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = $status !== 0 ? $status : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ms = (int) ((hrtime(true) - $start) / 1_000_000);

        // 1. Errore di trasporto (timeout, connessione interrotta, SSL...). In streaming puo' esserci testo parziale.
        if ($errno !== 0) {
            $c = ErrorClassifier::fromCurl($errno, $error);
            $partial = $stream && $text !== '';
            return new ProviderResult(false, $status, $text, $finish, $partial && $c['completion'] === 'PROVIDER_ERROR' ? 'PARTIALLY_RECEIVED' : $c['completion'],
                0, 0, $c['category'], $c['code'], $c['message'], $c['retryable'], null, $ms);
        }

        // 2. Errore HTTP.
        if ($status !== 200) {
            $c = ErrorClassifier::fromHttp($status, $raw !== '' ? $raw : $sse, $headers['retry-after'] ?? null);
            return new ProviderResult(false, $status, '', null, $c['completion'], 0, 0, $c['category'], $c['code'], $c['message'], $c['retryable'], $c['retryAfter'], $ms);
        }

        // 3a. Risposta in streaming.
        if ($stream) {
            $in = (int) ($usage['prompt_tokens'] ?? TokenEstimator::estimateMessages($messages));
            $out = (int) ($usage['completion_tokens'] ?? TokenEstimator::estimateText($text));
            if (!$done && $finish === null) {
                return new ProviderResult(false, 200, $text, null, 'PARTIALLY_RECEIVED', $in, $out, 'API_ERROR', 'STREAM_INCOMPLETE', 'Stream terminato senza segnale di fine.', true, null, $ms);
            }
            return $this->finalize($text, $finish, $in, $out, $ms);
        }

        // 3b. Risposta JSON.
        $j = json_decode($raw, true);
        if (!is_array($j) || !isset($j['choices'][0])) {
            return new ProviderResult(false, 200, '', null, 'INVALID_OUTPUT', 0, 0, 'AI_OUTPUT_ERROR', 'MALFORMED_RESPONSE', 'Risposta del provider vuota o non interpretabile.', true, null, $ms);
        }
        $content = $j['choices'][0]['message']['content'] ?? '';
        $content = is_string($content) ? $content : '';
        $in = (int) ($j['usage']['prompt_tokens'] ?? TokenEstimator::estimateMessages($messages));
        $out = (int) ($j['usage']['completion_tokens'] ?? TokenEstimator::estimateText($content));
        $fr = $j['choices'][0]['finish_reason'] ?? null;
        return $this->finalize($content, is_string($fr) ? $fr : null, $in, $out, $ms);
    }

    private function finalize(string $text, ?string $finish, int $in, int $out, int $ms): ProviderResult
    {
        if ($finish === 'length' && mb_strlen(trim($text)) < 20) {
            return new ProviderResult(false, 200, $text, $finish, 'OUTPUT_LIMIT_REACHED', $in, $out, 'AI_OUTPUT_ERROR', 'EMPTY_AT_LIMIT',
                'Il modello ha esaurito i token di output senza produrre una risposta utile (di solito un modello di ragionamento che "pensa" troppo a lungo): aumenta "Output massimo" dell\'agente oppure assegna un modello non di ragionamento.', false, null, $ms);
        }
        if ($finish === 'length') {
            // Richiesta riuscita ma output troncato: la ripresa e' compito del chiamante (Fase 6).
            return new ProviderResult(true, 200, $text, $finish, 'OUTPUT_LIMIT_REACHED', $in, $out, null, null, null, false, null, $ms);
        }
        if ($finish === 'content_filter') {
            return new ProviderResult(false, 200, $text, $finish, 'PROVIDER_ERROR', $in, $out, 'API_ERROR', 'CONTENT_FILTER', 'Risposta bloccata dal filtro contenuti del provider.', false, null, $ms);
        }
        if (trim($text) === '') {
            return new ProviderResult(false, 200, '', $finish, 'INVALID_OUTPUT', $in, $out, 'AI_OUTPUT_ERROR', 'EMPTY_RESPONSE', 'Il modello ha restituito una risposta vuota.', true, null, $ms);
        }
        return new ProviderResult(true, 200, $text, $finish, 'COMPLETED', $in, $out, null, null, null, false, null, $ms);
    }

    /**
     * Elenco dei modelli esposti dal provider (GET /models).
     *
     * @return array{ok:bool,models:list<string>,error:?string,code:?string}
     */
    public function listModels(string $baseUrl, string $apiKey, int $timeout = 30): array
    {
        $ch = curl_init(rtrim($baseUrl, '/') . '/models');
        $opts = [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (($ca = CaBundle::path()) !== null) {
            $opts[CURLOPT_CAINFO] = $ca;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($errno !== 0) {
            $c = ErrorClassifier::fromCurl($errno, curl_error($ch));
            return ['ok' => false, 'models' => [], 'error' => $c['message'], 'code' => $c['code']];
        }
        if ($status !== 200) {
            $c = ErrorClassifier::fromHttp($status, (string) $body);
            return ['ok' => false, 'models' => [], 'error' => $c['message'], 'code' => $c['code']];
        }
        $j = json_decode((string) $body, true);
        if (!is_array($j) || !isset($j['data']) || !is_array($j['data'])) {
            return ['ok' => false, 'models' => [], 'error' => 'Risposta /models non interpretabile.', 'code' => 'MALFORMED_RESPONSE'];
        }
        $ids = [];
        foreach ($j['data'] as $m) {
            if (is_array($m) && isset($m['id']) && is_string($m['id']) && $m['id'] !== '' && strlen($m['id']) <= 190) {
                $ids[] = $m['id'];
            }
        }
        return ['ok' => true, 'models' => array_values(array_unique($ids)), 'error' => null, 'code' => null];
    }
}
