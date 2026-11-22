<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Workspace\LineDiff;
use App\Workspace\WorkspaceManager;

final class WorkspaceController
{
    private WorkspaceManager $ws;

    public function __construct()
    {
        $this->ws = new WorkspaceManager();
    }

    private static function uid(Request $r): int
    {
        return (int) $r->attributes['user']['id'];
    }

    private function project(array $params): int
    {
        $id = (int) $params['id'];
        if (Database::fetchValue('SELECT id FROM projects WHERE id = ?', [$id]) === null) {
            throw new HttpException(404, 'Progetto non trovato.', 'NOT_FOUND');
        }
        return $id;
    }

    /** @return array<string,mixed> */
    private function file(array $params): array
    {
        return $this->ws->file((int) $params['id']) ?? throw new HttpException(404, 'File non trovato.', 'NOT_FOUND');
    }

    public function tree(Request $request, array $params): Response
    {
        $id = $this->project($params);
        $files = $this->ws->tree($id);
        return Response::json(['files' => $files, 'total_bytes' => array_sum(array_map(static fn(array $f): int => (int) $f['size_bytes'], $files))]);
    }

    public function search(Request $request, array $params): Response
    {
        return Response::json(['results' => $this->ws->search($this->project($params), is_string($request->query['q'] ?? null) ? $request->query['q'] : '')]);
    }

    public function operations(Request $request, array $params): Response
    {
        return Response::json(['operations' => $this->ws->operations($this->project($params))]);
    }

    public function export(Request $request, array $params): Response
    {
        $id = $this->project($params);
        $tmp = $this->ws->exportZip($id);
        $body = (string) file_get_contents($tmp);
        @unlink($tmp);
        return Response::download($body, 'workspace-progetto-' . $id . '-' . gmdate('Ymd-His') . '.zip', 'application/zip');
    }

    public function create(Request $request, array $params): Response
    {
        $id = $this->project($params);
        $in = $request->json();
        $r = $this->ws->userWrite($id, is_string($in['path'] ?? null) ? $in['path'] : '', is_string($in['content'] ?? null) ? $in['content'] : '', self::uid($request), 'Creato dall\'utente');
        return Response::json(['ok' => true, 'file' => $r], 201);
    }

    public function show(Request $request, array $params): Response
    {
        $f = $this->file($params);
        return Response::json(['file' => $f]);
    }

    public function history(Request $request, array $params): Response
    {
        $f = $this->file($params);
        return Response::json(['history' => $this->ws->history((int) $f['id'])]);
    }

    public function version(Request $request, array $params): Response
    {
        $f = $this->file($params);
        $v = Database::fetchOne('SELECT version_no, content, operation, created_at FROM file_versions WHERE file_id = ? AND version_no = ?', [(int) $f['id'], (int) $params['no']]) ?? throw new HttpException(404, 'Versione non trovata.', 'NOT_FOUND');
        return Response::json(['version' => $v]);
    }

    public function diff(Request $request, array $params): Response
    {
        $f = $this->file($params);
        $get = function (mixed $no) use ($f): string {
            if ($no === 'current' || $no === null) {
                return (string) $f['content'];
            }
            $c = Database::fetchValue('SELECT content FROM file_versions WHERE file_id = ? AND version_no = ?', [(int) $f['id'], (int) $no]);
            if ($c === null) {
                throw new HttpException(404, 'Versione non trovata.', 'NOT_FOUND');
            }
            return (string) $c;
        };
        $d = LineDiff::diff($get($request->query['from'] ?? null), $get($request->query['to'] ?? 'current'));
        return Response::json($d === null ? ['too_large' => true] : ['diff' => $d]);
    }

    public function save(Request $request, array $params): Response
    {
        $f = $this->file($params);
        $in = $request->json();
        $r = $this->ws->userWrite((int) $f['project_id'], (string) $f['path'], is_string($in['content'] ?? null) ? $in['content'] : '', self::uid($request), is_string($in['message'] ?? null) ? $in['message'] : null);
        return Response::json(['ok' => true, 'result' => $r]);
    }

    public function restore(Request $request, array $params): Response
    {
        $f = $this->file($params);
        $no = (int) ($request->json()['version_no'] ?? 0);
        return Response::json(['ok' => true, 'result' => $this->ws->restore((int) $f['id'], $no, self::uid($request))]);
    }

    public function sync(Request $request, array $params): Response
    {
        $f = $this->file($params);
        return Response::json(['ok' => true, 'result' => $this->ws->sync((int) $f['id'], self::uid($request))]);
    }

    public function delete(Request $request, array $params): Response
    {
        $f = $this->file($params);
        $this->ws->userDelete((int) $f['id'], self::uid($request));
        return Response::json(['ok' => true]);
    }

    public function download(Request $request, array $params): Response
    {
        $f = $this->file($params);
        return Response::download((string) $f['content'], basename((string) $f['path']), 'text/plain; charset=utf-8');
    }
}
