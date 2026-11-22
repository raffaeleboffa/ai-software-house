<?php
declare(strict_types=1);

namespace App\Providers;

/** Traduce errori HTTP / cURL in categoria, codice e retryability. Pura, testabile senza rete. */
final class ErrorClassifier
{
    /**
     * @return array{category:string,code:string,message:string,retryable:bool,retryAfter:?int,completion:string}
     */
    public static function fromHttp(int $status, string $body, ?string $retryAfterHeader = null): array
    {
        $message = self::extractMessage($body);
        $retryAfter = self::parseRetryAfter($retryAfterHeader);

        [$category, $code, $retryable, $completion] = match (true) {
            $status === 429 => ['RATE_LIMIT', 'HTTP_429', true, 'PROVIDER_ERROR'],
            $status === 400 => preg_match('/context|token|too long|maximum|exceed/i', $message) === 1
                ? ['API_ERROR', 'INPUT_TOKEN_LIMIT', false, 'PROVIDER_ERROR']
                : ['API_ERROR', 'BAD_REQUEST', false, 'PROVIDER_ERROR'],
            $status === 401, $status === 403 => ['API_ERROR', 'AUTH_FAILED', false, 'PROVIDER_ERROR'],
            $status === 404 => ['API_ERROR', 'NOT_FOUND', false, 'PROVIDER_ERROR'],
            $status === 408, $status === 504 => ['TIMEOUT', 'HTTP_' . $status, true, 'TIMEOUT'],
            $status >= 500 => ['API_ERROR', 'SERVER_ERROR_' . $status, true, 'PROVIDER_ERROR'],
            default => ['API_ERROR', 'HTTP_' . $status, false, 'PROVIDER_ERROR'],
        };

        return ['category' => $category, 'code' => $code, 'message' => "HTTP {$status}: {$message}", 'retryable' => $retryable, 'retryAfter' => $retryAfter, 'completion' => $completion];
    }

    /** @return array{category:string,code:string,message:string,retryable:bool,retryAfter:?int,completion:string} */
    public static function fromCurl(int $errno, string $error): array
    {
        return match (true) {
            $errno === 28 => ['category' => 'TIMEOUT', 'code' => 'CURL_TIMEOUT', 'message' => 'Timeout: il modello non ha risposto in tempo (' . $error . '). Il modello e\' lento o sovraccarico: prova un modello piu\' veloce, riduci "Output massimo" dell\'agente oppure aumenta il timeout in Provider AI.', 'retryable' => true, 'retryAfter' => null, 'completion' => 'TIMEOUT'],
            in_array($errno, [6, 7, 35, 52, 55, 56], true) => ['category' => 'API_ERROR', 'code' => 'CONNECTION_INTERRUPTED', 'message' => 'Connessione interrotta: ' . $error, 'retryable' => true, 'retryAfter' => null, 'completion' => 'CONNECTION_INTERRUPTED'],
            in_array($errno, [51, 58, 60, 77, 83], true) => ['category' => 'API_ERROR', 'code' => 'SSL_ERROR', 'message' => 'Errore SSL (' . $error . '). In XAMPP imposta curl.cainfo in php.ini oppure AI_CA_BUNDLE in .env.', 'retryable' => false, 'retryAfter' => null, 'completion' => 'PROVIDER_ERROR'],
            default => ['category' => 'API_ERROR', 'code' => 'CURL_' . $errno, 'message' => 'Errore di rete: ' . $error, 'retryable' => true, 'retryAfter' => null, 'completion' => 'PROVIDER_ERROR'],
        };
    }

    public static function parseRetryAfter(?string $h): ?int
    {
        if ($h === null || trim($h) === '') {
            return null;
        }
        $h = trim($h);
        if (ctype_digit($h)) {
            return min(3600, (int) $h);
        }
        $ts = strtotime($h);
        return $ts === false ? null : min(3600, max(0, $ts - time()));
    }

    private static function extractMessage(string $body): string
    {
        $j = json_decode($body, true);
        if (is_array($j)) {
            foreach ([$j['error']['message'] ?? null, $j['detail'] ?? null, $j['message'] ?? null, is_string($j['error'] ?? null) ? $j['error'] : null] as $m) {
                if (is_string($m) && $m !== '') {
                    return mb_substr($m, 0, 300);
                }
                if (is_array($m)) {
                    return mb_substr((string) json_encode($m, JSON_UNESCAPED_UNICODE), 0, 300);
                }
            }
        }
        $t = trim(strip_tags($body));
        return $t === '' ? 'risposta vuota' : mb_substr($t, 0, 300);
    }
}
