<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Csv;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\ExportService;
use App\TaskEngine\TaskRepository;

/** Esportazioni scaricabili (link diretti: funzionano con la sessione di accesso). */
final class ExportController
{
    private static function stamp(): string
    {
        return gmdate('Ymd-His');
    }

    private static function projectId(Request $r): ?int
    {
        $p = $r->query['project_id'] ?? null;
        return is_string($p) && ctype_digit($p) && (int) $p > 0 ? (int) $p : null;
    }

    private static function json(mixed $data, string $name): Response
    {
        return Response::download((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE), $name . '.json', 'application/json; charset=utf-8');
    }

    /** @param array{0:list<string>,1:list<list<mixed>>} $set */
    private static function table(array $set, string $name, Request $r): Response
    {
        if (($r->query['format'] ?? 'csv') === 'json') {
            $out = array_map(static fn(array $row): array => array_combine($set[0], $row), $set[1]);
            return self::json(['exported_at' => gmdate('c'), 'rows' => $out], $name);
        }
        return Response::download(Csv::encode($set[0], $set[1]), $name . '.csv', 'text/csv; charset=utf-8');
    }

    public function events(Request $request, array $params): Response
    {
        return self::table((new ExportService())->events(self::projectId($request)), 'eventi-' . self::stamp(), $request);
    }

    public function messages(Request $request, array $params): Response
    {
        $vis = is_string($request->query['visibility'] ?? null) ? $request->query['visibility'] : 'all';
        return self::table((new ExportService())->messages($vis, self::projectId($request)), 'comunicazioni-' . self::stamp(), $request);
    }

    public function logs(Request $request, array $params): Response
    {
        $lvl = is_string($request->query['level'] ?? null) ? $request->query['level'] : 'warning';
        return self::table((new ExportService())->logs($lvl), 'log-' . self::stamp(), $request);
    }

    public function aiRequests(Request $request, array $params): Response
    {
        return self::table((new ExportService())->aiRequests(), 'richieste-ai-' . self::stamp(), $request);
    }

    public function agents(Request $request, array $params): Response
    {
        return self::json((new ExportService())->agents(), 'agenti-' . self::stamp());
    }

    public function memory(Request $request, array $params): Response
    {
        $scope = is_string($request->query['scope'] ?? null) && in_array($request->query['scope'], ['agent', 'project', 'company'], true) ? $request->query['scope'] : null;
        return self::json((new ExportService())->memory($scope), 'memoria-' . self::stamp());
    }

    public function project(Request $request, array $params): Response
    {
        $id = (int) $params['id'];
        $svc = new ExportService();
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower((string) (Database::fetchValue('SELECT name FROM projects WHERE id = ?', [$id]) ?? 'progetto'))) ?: 'progetto';
        if (($request->query['format'] ?? 'md') === 'json') {
            return self::json($svc->projectData($id), 'progetto-' . trim($slug, '-') . '-' . self::stamp());
        }
        return Response::download($svc->projectMarkdown($id), 'progetto-' . trim($slug, '-') . '-' . self::stamp() . '.md', 'text/markdown; charset=utf-8');
    }

    /** Risultato di un singolo task (ultimo tentativo riuscito). */
    public function task(Request $request, array $params): Response
    {
        $tasks = new TaskRepository();
        $t = $tasks->find((int) $params['id']) ?? throw new HttpException(404, 'Task non trovato.', 'NOT_FOUND');
        $r = $tasks->lastResult((int) $t['id']);
        if ($r === null) {
            throw new HttpException(404, 'Questo task non ha ancora un risultato.', 'NO_RESULT');
        }
        $body = "# Task #{$t['number']} - {$t['title']}\n\n_{$t['agent_name']} · {$t['phase']} · {$t['status']}_\n\n" . trim((string) $r['content']) . "\n";
        return Response::download($body, 'task-' . $t['number'] . '-' . self::stamp() . '.md', 'text/markdown; charset=utf-8');
    }
}
