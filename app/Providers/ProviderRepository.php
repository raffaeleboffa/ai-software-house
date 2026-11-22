<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\Crypto;
use App\Core\Database;

final class ProviderRepository
{
    /** @return list<array<string,mixed>> */
    public function providers(): array
    {
        return Database::fetchAll('SELECT * FROM api_providers ORDER BY id');
    }

    /** @return array<string,mixed>|null */
    public function provider(int $id): ?array
    {
        return Database::fetchOne('SELECT * FROM api_providers WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function providerBySlug(string $slug): ?array
    {
        return Database::fetchOne('SELECT * FROM api_providers WHERE slug = ?', [$slug]);
    }

    /** @param array<string,int|bool> $d campi gia' validati */
    public function updateProvider(int $id, array $d): void
    {
        $allowed = ['is_enabled', 'rpm_limit', 'safety_buffer', 'window_seconds', 'max_concurrency', 'retry_max', 'retry_base_delay_s', 'retry_max_delay_s', 'request_timeout_s'];
        $set = [];
        $params = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $d)) {
                $set[] = "{$col} = ?";
                $params[] = is_bool($d[$col]) ? (int) $d[$col] : $d[$col];
            }
        }
        if ($set !== []) {
            $params[] = $id;
            Database::execute('UPDATE api_providers SET ' . implode(', ', $set) . ' WHERE id = ?', $params);
        }
    }

    /** @return list<array<string,mixed>> senza la chiave cifrata */
    public function credentials(int $providerId): array
    {
        return Database::fetchAll(
            'SELECT id, provider_id, label, key_hint, is_active, rpm_limit, blocked_until, block_reason, last_used_at, last_error, created_at
             FROM provider_credentials WHERE provider_id = ? ORDER BY id',
            [$providerId]
        );
    }

    /** @return array<string,mixed>|null include api_key_encrypted: usare solo dentro il Provider Manager */
    public function credentialFull(int $id): ?array
    {
        return Database::fetchOne('SELECT * FROM provider_credentials WHERE id = ?', [$id]);
    }

    public function addCredential(int $providerId, string $label, string $apiKey, ?int $rpmLimit, ?int $userId): int
    {
        return Database::insert(
            'INSERT INTO provider_credentials (provider_id, label, api_key_encrypted, key_hint, rpm_limit, created_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$providerId, $label, Crypto::encrypt($apiKey), '...' . substr($apiKey, -4), $rpmLimit, $userId]
        );
    }

    /** @param array<string,mixed> $d label, is_active, rpm_limit */
    public function updateCredential(int $id, array $d): void
    {
        $set = [];
        $params = [];
        foreach (['label', 'is_active', 'rpm_limit'] as $col) {
            if (array_key_exists($col, $d)) {
                $set[] = "{$col} = ?";
                $params[] = is_bool($d[$col]) ? (int) $d[$col] : $d[$col];
            }
        }
        if (($d['clear_block'] ?? false) === true) {
            $set[] = 'blocked_until = NULL, block_reason = NULL';
        }
        if ($set !== []) {
            $params[] = $id;
            Database::execute('UPDATE provider_credentials SET ' . implode(', ', $set) . ' WHERE id = ?', $params);
        }
    }

    public function deleteCredential(int $id): bool
    {
        return Database::execute('DELETE FROM provider_credentials WHERE id = ?', [$id]) > 0;
    }

    /** Credenziale attiva, non in cooldown, usata meno di recente (round-robin). @return array<string,mixed>|null */
    public function pickCredential(int $providerId): ?array
    {
        return Database::fetchOne(
            "SELECT * FROM provider_credentials
             WHERE provider_id = ? AND is_active = 1 AND (blocked_until IS NULL OR blocked_until <= NOW(3))
             ORDER BY COALESCE(last_used_at, '1970-01-01') ASC, id ASC LIMIT 1",
            [$providerId]
        );
    }

    /** ms prima che una credenziale attiva si liberi; null se non ce ne sono di attive. */
    public function msUntilCredentialAvailable(int $providerId): ?int
    {
        $v = Database::fetchValue(
            'SELECT MIN(GREATEST(0, TIMESTAMPDIFF(MICROSECOND, NOW(3), COALESCE(blocked_until, NOW(3))))) FROM provider_credentials WHERE provider_id = ? AND is_active = 1',
            [$providerId]
        );
        return $v === null ? null : (int) ceil(((int) $v) / 1000) + 25;
    }

    public function touchCredential(int $id, ?string $error): void
    {
        Database::execute(
            'UPDATE provider_credentials SET last_used_at = NOW(3), last_error = ? WHERE id = ?',
            [$error === null ? null : mb_substr($error, 0, 255), $id]
        );
    }

    /** @return list<array<string,mixed>> */
    public function models(int $providerId): array
    {
        return Database::fetchAll(
            'SELECT * FROM provider_models WHERE provider_id = ? ORDER BY is_enabled DESC, model_id ASC',
            [$providerId]
        );
    }

    /** @return array<string,mixed>|null */
    public function model(int $id): ?array
    {
        return Database::fetchOne('SELECT * FROM provider_models WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function firstEnabledModel(int $providerId): ?array
    {
        return Database::fetchOne('SELECT * FROM provider_models WHERE provider_id = ? AND is_enabled = 1 ORDER BY id LIMIT 1', [$providerId]);
    }

    /** @param list<string> $ids @return int numero di modelli nuovi */
    public function upsertModels(int $providerId, array $ids): int
    {
        $new = 0;
        foreach ($ids as $mid) {
            $new += Database::execute('INSERT IGNORE INTO provider_models (provider_id, model_id) VALUES (?, ?)', [$providerId, $mid]);
        }
        return $new;
    }

    /** @param array<string,mixed> $d */
    public function updateModel(int $id, array $d): void
    {
        $set = [];
        $params = [];
        foreach (['display_name', 'purpose', 'context_window', 'max_output_tokens', 'rpm_limit', 'is_enabled'] as $col) {
            if (array_key_exists($col, $d)) {
                $set[] = "{$col} = ?";
                $params[] = is_bool($d[$col]) ? (int) $d[$col] : $d[$col];
            }
        }
        if ($set !== []) {
            $params[] = $id;
            Database::execute('UPDATE provider_models SET ' . implode(', ', $set) . ' WHERE id = ?', $params);
        }
    }
}
