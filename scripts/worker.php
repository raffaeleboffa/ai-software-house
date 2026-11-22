<?php
declare(strict_types=1);

// Worker in background. Di norma lo avvia l'app (pulsante "Avvia worker"); uso manuale:
//   php scripts/worker.php --name=worker-1
if (PHP_SAPI !== 'cli') {
    exit("Solo CLI.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Workers\Worker;

set_time_limit(0);
$name = 'worker-1';
foreach ($argv as $a) {
    if (str_starts_with($a, '--name=') && preg_match('/^[a-z0-9-]{1,40}$/', substr($a, 7)) === 1) {
        $name = substr($a, 7);
    }
}
(new Worker($name))->run();
