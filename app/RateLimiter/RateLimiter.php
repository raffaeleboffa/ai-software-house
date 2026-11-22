<?php
declare(strict_types=1);

namespace App\RateLimiter;

use App\Core\Config;
use App\Core\Database;

/**
 * Rate limiter CENTRALE, condiviso da tutti gli agenti e da tutti i processi PHP.
 *
 * Serializzazione: ogni decisione avviene in una transazione che blocca (FOR UPDATE) la riga
 * della credenziale; due processi concorrenti sulla stessa API key non possono quindi
 * ottenere lo stesso slot. L'orologio e' quello del database (NOW(3)), non quello di PHP.
 *
 * Controlli, nell'ordine: cooldown (429/Retry-After) -> concorrenza -> RPM per chiave
 * -> RPM per modello (se configurato). La soglia operativa e' rpm_limit - safety_buffer.
 */
final class RateLimiter
{
    /**
     * @param array<string,mixed>      $provider
     * @param array<string,mixed>      $credential
     * @param array<string,mixed>|null $model
     * @return array{granted:bool,slot_id:?int,wait_ms:int,reason:string}
     */
    public function acquire(array $provider, array $credential, ?array $model, ?int $requestId): array
    {
        return Database::transaction(function () use ($provider, $credential, $model, $requestId): array {
            $cid = (int) $credential['id'];
            $row = Database::fetchOne(
                'SELECT id, is_active, rpm_limit, TIMESTAMPDIFF(MICROSECOND, NOW(3), blocked_until) AS block_us
                 FROM provider_credentials WHERE id = ? FOR UPDATE',
                [$cid]
            );
            if ($row === null || (int) $row['is_active'] !== 1) {
                return self::deny(5000, 'credential_unavailable');
            }
            if ($row['block_us'] !== null && (int) $row['block_us'] > 0) {
                return self::deny((int) ceil((int) $row['block_us'] / 1000) + 25, 'cooldown');
            }

            Database::execute(
                'UPDATE rate_limit_slots SET released_at = NOW(3) WHERE credential_id = ? AND released_at IS NULL AND lease_until < NOW(3)',
                [$cid]
            );
            $inflight = (int) Database::fetchValue(
                'SELECT COUNT(*) FROM rate_limit_slots WHERE credential_id = ? AND released_at IS NULL',
                [$cid]
            );
            if ($inflight >= (int) $provider['max_concurrency']) {
                return self::deny(750, 'concurrency');
            }

            $window = max(1, (int) $provider['window_seconds']);
            $buffer = (int) $provider['safety_buffer'];
            $limit = (int) ($row['rpm_limit'] ?? $provider['rpm_limit']);
            $wait = $this->windowWait('credential_id', $cid, max(1, $limit - $buffer), $window);
            if ($wait > 0) {
                return self::deny($wait, 'rpm_key');
            }
            if ($model !== null && $model['rpm_limit'] !== null) {
                $wait = $this->windowWait('model_row_id', (int) $model['id'], max(1, (int) $model['rpm_limit'] - $buffer), $window);
                if ($wait > 0) {
                    return self::deny($wait, 'rpm_model');
                }
            }

            $lease = max((int) $provider['request_timeout_s'], (int) Config::get('ai.max_total_seconds', 1200)) + 30;
            $slotId = Database::insert(
                'INSERT INTO rate_limit_slots (provider_id, credential_id, model_row_id, request_id, granted_at, lease_until)
                 VALUES (?, ?, ?, ?, NOW(3), DATE_ADD(NOW(3), INTERVAL ? SECOND))',
                [(int) $provider['id'], $cid, $model['id'] ?? null, $requestId, $lease]
            );
            if (random_int(1, 100) === 1) {
                Database::execute('DELETE FROM rate_limit_slots WHERE granted_at < DATE_SUB(NOW(3), INTERVAL 1 HOUR)');
                Database::execute('DELETE FROM rate_limit_events WHERE created_at < DATE_SUB(NOW(3), INTERVAL 30 DAY)');
            }
            return ['granted' => true, 'slot_id' => $slotId, 'wait_ms' => 0, 'reason' => 'granted'];
        });
    }

    public function release(?int $slotId): void
    {
        if ($slotId !== null) {
            Database::execute('UPDATE rate_limit_slots SET released_at = NOW(3) WHERE id = ? AND released_at IS NULL', [$slotId]);
        }
    }

    /** Blocca la credenziale per $seconds (es. dopo un 429 o un Retry-After). Non accorcia mai un blocco esistente. */
    public function registerCooldown(int $providerId, int $credentialId, ?int $requestId, float $seconds, string $reason): void
    {
        $us = (int) round($seconds * 1_000_000);
        Database::execute(
            'UPDATE provider_credentials
             SET blocked_until = GREATEST(COALESCE(blocked_until, NOW(3)), DATE_ADD(NOW(3), INTERVAL ? MICROSECOND)), block_reason = ?
             WHERE id = ?',
            [$us, mb_substr($reason, 0, 190), $credentialId]
        );
        $this->event($providerId, $credentialId, $requestId, 'COOLDOWN_SET', (int) round($seconds * 1000), $reason);
    }

    public function event(int $providerId, ?int $credentialId, ?int $requestId, string $type, int $waitMs = 0, ?string $detail = null): void
    {
        Database::execute(
            'INSERT INTO rate_limit_events (provider_id, credential_id, request_id, event_type, wait_ms, detail) VALUES (?, ?, ?, ?, ?, ?)',
            [$providerId, $credentialId, $requestId, $type, max(0, $waitMs), $detail === null ? null : mb_substr($detail, 0, 255)]
        );
    }

    /** Millisecondi da attendere perche' la finestra torni sotto soglia (0 = libero). */
    private function windowWait(string $column, int $id, int $threshold, int $window): int
    {
        if (!in_array($column, ['credential_id', 'model_row_id'], true)) {
            throw new \LogicException('Colonna non ammessa.');
        }
        $count = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM rate_limit_slots WHERE {$column} = ? AND granted_at > DATE_SUB(NOW(3), INTERVAL ? SECOND)",
            [$id, $window]
        );
        if ($count < $threshold) {
            return 0;
        }
        // Lo slot che deve uscire dalla finestra perche' il conteggio scenda sotto soglia.
        $offset = $count - $threshold;
        $us = Database::fetchValue(
            "SELECT TIMESTAMPDIFF(MICROSECOND, NOW(3), DATE_ADD(granted_at, INTERVAL ? SECOND))
             FROM rate_limit_slots WHERE {$column} = ? AND granted_at > DATE_SUB(NOW(3), INTERVAL ? SECOND)
             ORDER BY granted_at ASC LIMIT 1 OFFSET {$offset}",
            [$window, $id, $window]
        );
        return max(100, (int) ceil(((int) $us) / 1000) + 25);
    }

    /** @return array{granted:bool,slot_id:?int,wait_ms:int,reason:string} */
    private static function deny(int $waitMs, string $reason): array
    {
        return ['granted' => false, 'slot_id' => null, 'wait_ms' => $waitMs, 'reason' => $reason];
    }
}
