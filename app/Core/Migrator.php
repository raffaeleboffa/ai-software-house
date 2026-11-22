<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Migrazioni SQL versionate: database/migrations/NNN_nome.sql.
 * Le migrazioni applicate sono immutabili (checksum SHA-256 verificato).
 * Attenzione: il DDL MySQL fa commit implicito, quindi una migrazione che
 * fallisce a meta' non e' annullabile automaticamente.
 */
final class Migrator
{
    private PDO $pdo;

    public function __construct(private readonly string $dir, ?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(64) NOT NULL PRIMARY KEY,
                name VARCHAR(190) NOT NULL,
                checksum CHAR(64) NOT NULL,
                execution_ms INT UNSIGNED NOT NULL,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /** @return array<string,array{version:string,name:string,path:string,checksum:string}> */
    public function files(): array
    {
        $files = [];
        foreach (glob(rtrim($this->dir, '/') . '/*.sql') ?: [] as $path) {
            if (!preg_match('/^(\d{3,})_([a-z0-9_]+)\.sql$/', basename($path), $m)) {
                throw new \RuntimeException('Nome migrazione non valido: ' . basename($path));
            }
            $files[$m[1]] = [
                'version' => $m[1],
                'name' => $m[2],
                'path' => $path,
                'checksum' => hash('sha256', (string) file_get_contents($path)),
            ];
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /** @return array{applied:list<array<string,mixed>>,pending:list<array<string,string>>} */
    public function status(): array
    {
        $this->ensureTable();
        $applied = [];
        foreach ($this->pdo->query('SELECT version, name, checksum, applied_at FROM schema_migrations ORDER BY version') as $row) {
            $applied[$row['version']] = $row;
        }
        $files = $this->files();
        foreach ($applied as $v => $row) {
            if (!isset($files[$v])) {
                throw new \RuntimeException("Migrazione applicata {$v} ({$row['name']}) mancante su disco.");
            }
            if (!hash_equals((string) $row['checksum'], $files[$v]['checksum'])) {
                throw new \RuntimeException("La migrazione {$v} e' stata modificata dopo l'applicazione. Crea una nuova migrazione.");
            }
        }
        return ['applied' => array_values($applied), 'pending' => array_values(array_diff_key($files, $applied))];
    }

    public function pendingCount(): int
    {
        return count($this->status()['pending']);
    }

    /** @return list<string> versioni applicate in questa esecuzione */
    public function migrate(): array
    {
        $this->ensureTable();
        $lock = (int) $this->pdo->query("SELECT GET_LOCK('aish_migrations', 10)")->fetchColumn();
        if ($lock !== 1) {
            throw new \RuntimeException('Impossibile ottenere il lock delle migrazioni (un altro processo sta migrando?).');
        }
        $done = [];
        try {
            foreach ($this->status()['pending'] as $m) {
                $start = hrtime(true);
                foreach (SqlSplitter::split((string) file_get_contents($m['path'])) as $stmt) {
                    try {
                        $this->pdo->exec($stmt);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException(
                            "Migrazione {$m['version']}_{$m['name']} fallita: {$e->getMessage()}\nIstruzione: " . substr($stmt, 0, 300),
                            0,
                            $e
                        );
                    }
                }
                $ms = (int) ((hrtime(true) - $start) / 1_000_000);
                $ins = $this->pdo->prepare('INSERT INTO schema_migrations (version, name, checksum, execution_ms) VALUES (?, ?, ?, ?)');
                $ins->execute([$m['version'], $m['name'], $m['checksum'], $ms]);
                $done[] = $m['version'] . '_' . $m['name'];
            }
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('aish_migrations')");
        }
        return $done;
    }
}
