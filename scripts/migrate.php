<?php
declare(strict_types=1);

// Uso: php scripts/migrate.php [migrate|status]
if (PHP_SAPI !== 'cli') {
    exit("Solo CLI.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Migrator;

$cmd = $argv[1] ?? 'migrate';
$migrator = new Migrator(BASE_PATH . '/database/migrations');

switch ($cmd) {
    case 'status':
        $s = $migrator->status();
        foreach ($s['applied'] as $m) {
            echo "[applicata] {$m['version']}_{$m['name']}  ({$m['applied_at']})\n";
        }
        foreach ($s['pending'] as $m) {
            echo "[in attesa] {$m['version']}_{$m['name']}\n";
        }
        break;
    case 'migrate':
        $done = $migrator->migrate();
        echo $done === [] ? "Nessuna migrazione da applicare.\n" : 'Applicate: ' . implode(', ', $done) . "\n";
        break;
    default:
        fwrite(STDERR, "Comando sconosciuto: {$cmd}\n");
        exit(2);
}
