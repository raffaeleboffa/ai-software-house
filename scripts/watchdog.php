<?php
declare(strict_types=1);

// Controllo periodico (facoltativo): recupera i task orfani e riavvia i worker se sono morti.
// Pensato per l'Utilita' di pianificazione di Windows: vedi scripts/windows/installa-watchdog.bat
if (PHP_SAPI !== 'cli') {
    exit("Solo CLI.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\TaskEngine\TaskScheduler;
use App\Workers\Supervisor;

try {
    $recovered = (new TaskScheduler())->recoverOrphans();
    $r = (new Supervisor())->maintain(true);
    echo gmdate('c') . ' recuperati=' . $recovered . ' riavviati=' . implode(',', $r['spawned']) . ($r['note'] ? ' nota=' . $r['note'] : '') . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[watchdog] ' . $e->getMessage() . "\n");
    exit(1);
}
