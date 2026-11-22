<?php
declare(strict_types=1);

namespace App\Workers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Orchestrator\EventManager;

/**
 * Mantiene attivo il numero di worker richiesto (riavvio automatico).
 * Chi lo esegue: qualsiasi pagina aperta (ogni ~6 s), i worker ancora vivi tra un task e l'altro
 * e, facoltativamente, un'attivita' pianificata di Windows (scripts/watchdog.php) che copre anche
 * il caso "browser chiuso e tutti i worker morti".
 * Riavvia solo se c'e' lavoro da fare e non oltre il tetto orario (evita cicli di crash infiniti).
 */
final class Supervisor
{
    public function __construct(
        private readonly WorkerRegistry $registry = new WorkerRegistry(),
        private readonly EventManager $events = new EventManager(),
    ) {
    }

    /** @return array{spawned:list<string>,note:?string} */
    public function maintain(bool $force = false): array
    {
        $desired = $this->registry->desired();
        if ($desired <= 0) {
            return ['spawned' => [], 'note' => null];
        }
        // Un solo controllo ogni 30 s, anche con piu' pagine/worker che lo chiamano.
        $stamp = BASE_PATH . '/storage/cache/supervisor.stamp';
        if (!$force && is_file($stamp) && time() - (int) filemtime($stamp) < 30) {
            return ['spawned' => [], 'note' => null];
        }
        if (!is_dir(dirname($stamp))) {
            @mkdir(dirname($stamp), 0775, true);
        }
        @touch($stamp);

        $alive = count(array_filter($this->registry->all(), static fn(array $w): bool => (int) $w['alive'] === 1 && $w['name'] !== 'browser'));
        $missing = $desired - $alive;
        if ($missing <= 0) {
            return ['spawned' => [], 'note' => null];
        }

        // Niente da fare = niente worker (si riavviano quando arriva lavoro).
        $work = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM tasks t JOIN projects p ON p.id = t.project_id
             WHERE p.status IN ('PLANNING','RUNNING') AND t.status IN ('PENDING','READY','RUNNING')"
        );
        if ($work === 0) {
            return ['spawned' => [], 'note' => 'nessun lavoro in coda'];
        }

        $max = (int) Config::get('workflow.max_restarts_per_hour', 6);
        $recent = (int) Database::fetchValue("SELECT COUNT(*) FROM system_events WHERE event_type = 'WORKER_RESTARTED' AND created_at > DATE_SUB(NOW(3), INTERVAL 1 HOUR)");
        if ($recent >= $max) {
            $already = (int) Database::fetchValue("SELECT COUNT(*) FROM system_events WHERE event_type = 'WORKER_RESTART_LIMIT' AND created_at > DATE_SUB(NOW(3), INTERVAL 1 HOUR)");
            if ($already === 0) {
                $this->events->emit('WORKER_RESTART_LIMIT', "I worker si sono fermati {$recent} volte nell'ultima ora: riavvio automatico sospeso. Controlla storage/logs/worker-N.log e Impostazioni > Log di sistema.");
            }
            return ['spawned' => [], 'note' => 'limite di riavvii raggiunto'];
        }

        try {
            $r = $this->registry->spawn($missing, false);
        } catch (\Throwable $e) {
            Logger::exception($e, 'supervisor', 'WORKER_ERROR');
            $this->events->emit('WORKER_RESTART_FAILED', 'Impossibile riavviare i worker: ' . $e->getMessage());
            return ['spawned' => [], 'note' => $e->getMessage()];
        }
        foreach ($r['started'] as $name) {
            $this->events->emit('WORKER_RESTARTED', "Worker {$name} riavviato automaticamente.");
        }
        foreach ($r['errors'] as $err) {
            $this->events->emit('WORKER_RESTART_FAILED', $err);
        }
        return ['spawned' => $r['started'], 'note' => null];
    }
}
