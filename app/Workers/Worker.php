<?php
declare(strict_types=1);

namespace App\Workers;

use App\Core\Database;
use App\Core\Logger;
use App\TaskEngine\TaskExecutor;
use App\TaskEngine\TaskScheduler;

/** Ciclo di lavoro: un'unita' di lavoro per volta, la stessa logica sia da CLI sia dal browser. */
final class Worker
{
    private int $lastRecovery = 0;

    public function __construct(
        private readonly string $name,
        private readonly WorkerRegistry $registry = new WorkerRegistry(),
        private readonly TaskScheduler $scheduler = new TaskScheduler(),
        private readonly TaskExecutor $executor = new TaskExecutor(),
    ) {
    }

    /** Ciclo persistente (CLI). Si ferma su richiesta, dopo $maxSeconds o dopo troppi errori consecutivi. */
    public function run(int $maxSeconds = 21600, int $idleMs = 2000): void
    {
        $this->registry->register($this->name, getmypid() ?: null);
        Logger::info("Worker {$this->name} avviato", ['pid' => getmypid()], 'worker', 'WORKER_ERROR');
        $start = time();
        $errors = 0;
        while (true) {
            try {
                if ($this->registry->shouldStop($this->name) || time() - $start > $maxSeconds) {
                    break;
                }
                $worked = $this->tick();
                $errors = 0;
                if (!$worked) {
                    usleep($idleMs * 1000);
                }
            } catch (\Throwable $e) {
                $errors++;
                Logger::exception($e, 'worker', 'WORKER_ERROR', ['worker' => $this->name, 'consecutive_errors' => $errors]);
                Database::setConnection(null); // riconnessione (es. "MySQL server has gone away")
                if ($errors >= 10) {
                    break;
                }
                sleep(5);
                try {
                    $this->registry->noteError($this->name, $e->getMessage());
                } catch (\Throwable) {
                }
            }
        }
        try {
            $this->registry->markStopped($this->name);
        } catch (\Throwable) {
        }
        Logger::info("Worker {$this->name} fermato", [], 'worker', 'WORKER_ERROR');
    }

    /** @return bool true se ha eseguito un task */
    public function tick(): bool
    {
        $this->registry->heartbeat($this->name, 'IDLE', null);
        if (time() - $this->lastRecovery > 30) {
            $this->scheduler->recoverOrphans();
            $this->lastRecovery = time();
        }
        try {
            (new \App\Notifications\NotificationManager())->remind();
            (new Supervisor())->maintain();
        } catch (\Throwable) {
        }
        $this->scheduler->refreshReadiness();
        $task = $this->scheduler->claimNext($this->name);
        if ($task === null) {
            return false;
        }
        $this->registry->heartbeat($this->name, 'RUNNING', (int) $task['id']);
        try {
            $this->executor->execute($task, $this->name);
        } finally {
            $this->registry->taskDone($this->name);
            $this->registry->heartbeat($this->name, 'IDLE', null);
        }
        return true;
    }
}
