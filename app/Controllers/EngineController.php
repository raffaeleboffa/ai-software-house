<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Orchestrator\EventManager;
use App\Workers\PhpLocator;
use App\Workers\Supervisor;
use App\Workers\Worker;
use App\Workers\WorkerRegistry;

final class EngineController
{
    public function status(Request $request, array $params): Response
    {
        $reg = new WorkerRegistry();
        // Autoguarigione: ogni pagina aperta controlla (al massimo ogni 30 s) che i worker richiesti siano vivi.
        $restarted = [];
        try {
            $restarted = (new Supervisor())->maintain()['spawned'];
        } catch (\Throwable) {
        }
        $counts = [];
        foreach (Database::fetchAll("SELECT t.status, COUNT(*) AS n FROM tasks t JOIN projects p ON p.id = t.project_id WHERE p.status IN ('PLANNING','RUNNING','AWAITING_APPROVAL') GROUP BY t.status") as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        return Response::json([
            'workers' => $reg->all(), 'alive_workers' => $reg->aliveCount(), 'tasks' => $counts,
            'desired_workers' => $reg->desired(), 'restarted' => $restarted,
            'php_cli' => PhpLocator::cli(), 'last_event_id' => (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM system_events'),
        ]);
    }

    public function startWorkers(Request $request, array $params): Response
    {
        $n = (int) ($request->json()['count'] ?? 1);
        if ($n < 1 || $n > 4) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['count' => 'Da 1 a 4.']);
        }
        session_write_close();
        $reg = new WorkerRegistry();
        $r = $reg->spawn($n);
        // Avviare dei worker attiva anche il riavvio automatico: se muoiono vengono rimpiazzati.
        $reg->setDesired(max($reg->desired(), $n), (int) $request->attributes['user']['id']);
        return Response::json(['ok' => $r['started'] !== [], 'started' => $r['started'], 'errors' => $r['errors'], 'desired_workers' => $reg->desired()]);
    }

    public function stopWorkers(Request $request, array $params): Response
    {
        $reg = new WorkerRegistry();
        $reg->setDesired(0, (int) $request->attributes['user']['id']); // fermati a mano = niente riavvio automatico
        return Response::json(['ok' => true, 'requested' => $reg->requestStopAll()]);
    }

    /** Numero di worker da mantenere attivi (0 = gestione manuale). */
    public function settings(Request $request, array $params): Response
    {
        $n = $request->json()['desired_workers'] ?? null;
        if (!is_numeric($n) || (int) $n < 0 || (int) $n > 4) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['desired_workers' => 'Da 0 (manuale) a 4.']);
        }
        (new WorkerRegistry())->setDesired((int) $n, (int) $request->attributes['user']['id']);
        return Response::json(['ok' => true]);
    }

    public function removeWorker(Request $request, array $params): Response
    {
        $name = (string) $params['name'];
        if (preg_match('/^[a-z0-9-]{1,40}$/', $name) !== 1) {
            throw new HttpException(422, 'Nome non valido.', 'VALIDATION_FAILED', 'VALIDATION_ERROR');
        }
        if (!(new WorkerRegistry())->remove($name)) {
            throw new HttpException(404, 'Worker non trovato.', 'NOT_FOUND');
        }
        return Response::json(['ok' => true]);
    }

    public function cleanupWorkers(Request $request, array $params): Response
    {
        return Response::json(['ok' => true, 'removed' => (new WorkerRegistry())->removeInactive()]);
    }

    /** Un'unita' di lavoro eseguita dal browser (motore "nel browser"). */
    public function tick(Request $request, array $params): Response
    {
        session_write_close();
        @set_time_limit(1500);
        ignore_user_abort(true);
        $worked = (new Worker('browser'))->tick();
        return Response::json(['worked' => $worked]);
    }

    public function events(Request $request, array $params): Response
    {
        $q = $request->query;
        $ev = new EventManager();
        $project = isset($q['project_id']) && ctype_digit((string) $q['project_id']) ? (int) $q['project_id'] : null;
        if (isset($q['after']) && ctype_digit((string) $q['after'])) {
            $rows = $ev->since((int) $q['after'], (int) ($q['limit'] ?? 100), $project);
        } else {
            $rows = array_reverse($ev->latest((int) ($q['limit'] ?? 30), $project));
        }
        $last = $rows === [] ? (int) ($q['after'] ?? 0) : (int) end($rows)['id'];
        return Response::json(['events' => $rows, 'last_id' => $last]);
    }
}
