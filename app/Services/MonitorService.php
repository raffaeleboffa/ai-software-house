<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Providers\ProviderRepository;

/** Dati dell'API Monitor: tutto letto dal database, nessun valore calcolato "a mano" o simulato. */
final class MonitorService
{
    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        $repo = new ProviderRepository();
        $out = ['server_time_utc' => gmdate('c'), 'providers' => []];

        foreach ($repo->providers() as $p) {
            $pid = (int) $p['id'];
            $window = (int) $p['window_seconds'];
            $threshold = max(1, (int) $p['rpm_limit'] - (int) $p['safety_buffer']);

            $queue = [];
            foreach (Database::fetchAll('SELECT status, COUNT(*) AS n FROM ai_requests WHERE provider_id = ? GROUP BY status', [$pid]) as $r) {
                $queue[$r['status']] = (int) $r['n'];
            }
            $stats = Database::fetchOne(
                "SELECT COUNT(*) AS completed, AVG(exec_ms) AS avg_ms, COALESCE(SUM(input_tokens),0) AS tin, COALESCE(SUM(output_tokens),0) AS tout,
                        COALESCE(SUM(completion_status = 'OUTPUT_LIMIT_REACHED'),0) AS truncated
                 FROM ai_requests WHERE provider_id = ? AND status = 'COMPLETED' AND finished_at > DATE_SUB(NOW(3), INTERVAL 24 HOUR)",
                [$pid]
            ) ?? [];
            $failed24 = (int) Database::fetchValue("SELECT COUNT(*) FROM ai_requests WHERE provider_id = ? AND status = 'FAILED' AND finished_at > DATE_SUB(NOW(3), INTERVAL 24 HOUR)", [$pid]);
            $http429 = (int) Database::fetchValue(
                'SELECT COUNT(*) FROM ai_request_attempts a JOIN ai_requests r ON r.id = a.request_id
                 WHERE r.provider_id = ? AND a.http_status = 429 AND a.started_at > DATE_SUB(NOW(3), INTERVAL 24 HOUR)',
                [$pid]
            );

            $out['providers'][] = [
                'id' => $pid,
                'slug' => $p['slug'],
                'name' => $p['name'],
                'enabled' => (bool) $p['is_enabled'],
                'limits' => [
                    'rpm_limit' => (int) $p['rpm_limit'], 'operating_threshold' => $threshold, 'window_seconds' => $window,
                    'max_concurrency' => (int) $p['max_concurrency'],
                ],
                'current_rpm' => (int) Database::fetchValue(
                    'SELECT COUNT(*) FROM rate_limit_slots WHERE provider_id = ? AND granted_at > DATE_SUB(NOW(3), INTERVAL ? SECOND)',
                    [$pid, $window]
                ),
                'in_flight' => (int) Database::fetchValue(
                    'SELECT COUNT(*) FROM rate_limit_slots WHERE provider_id = ? AND released_at IS NULL AND lease_until > NOW(3)',
                    [$pid]
                ),
                'queue' => $queue,
                'last_24h' => [
                    'completed' => (int) ($stats['completed'] ?? 0),
                    'failed' => $failed24,
                    'http_429' => $http429,
                    'avg_response_ms' => isset($stats['avg_ms']) ? (int) round((float) $stats['avg_ms']) : null,
                    'input_tokens' => (int) ($stats['tin'] ?? 0),
                    'output_tokens' => (int) ($stats['tout'] ?? 0),
                    'truncated_responses' => (int) ($stats['truncated'] ?? 0),
                ],
                'by_model' => Database::fetchAll(
                    "SELECT m.model_id, COUNT(*) AS requests, COALESCE(SUM(r.input_tokens),0) AS input_tokens, COALESCE(SUM(r.output_tokens),0) AS output_tokens
                     FROM ai_requests r JOIN provider_models m ON m.id = r.model_row_id
                     WHERE r.provider_id = ? AND r.status = 'COMPLETED' AND r.finished_at > DATE_SUB(NOW(3), INTERVAL 24 HOUR)
                     GROUP BY m.model_id ORDER BY requests DESC LIMIT 10",
                    [$pid]
                ),
                'credentials' => array_map(static fn(array $c): array => [
                    'id' => (int) $c['id'], 'label' => $c['label'], 'hint' => $c['key_hint'], 'active' => (bool) $c['is_active'],
                    'blocked_until' => $c['blocked_until'], 'block_reason' => $c['block_reason'], 'last_error' => $c['last_error'],
                ], $repo->credentials($pid)),
            ];
        }

        $out['recent_requests'] = Database::fetchAll(
            "SELECT r.id, r.status, r.completion_status, r.priority, r.attempts, r.exec_ms, r.wait_ms, r.input_tokens, r.output_tokens,
                    r.error_code, r.queued_at, m.model_id
             FROM ai_requests r LEFT JOIN provider_models m ON m.id = r.model_row_id
             ORDER BY r.id DESC LIMIT 15"
        );
        return $out;
    }
}
