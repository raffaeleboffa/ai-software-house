<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Memory\MemoryManager;
use App\Memory\MemoryRepository;

final class MemoryController
{
    private static function actor(Request $r): array
    {
        return ['user_id' => (int) $r->attributes['user']['id'], 'user_role' => (string) $r->attributes['user']['role']];
    }

    public function index(Request $request, array $params): Response
    {
        $q = $request->query;
        $scope = is_string($q['scope'] ?? null) && isset(MemoryManager::KINDS[$q['scope']]) ? $q['scope'] : null;
        $rows = (new MemoryRepository())->search([
            'scope' => $scope,
            'scope_id' => isset($q['scope_id']) && ctype_digit((string) $q['scope_id']) ? (int) $q['scope_id'] : null,
            'kind' => is_string($q['kind'] ?? null) ? $q['kind'] : null,
            'q' => is_string($q['q'] ?? null) ? mb_substr($q['q'], 0, 100) : null,
            'include_inactive' => ($q['archived'] ?? '') === '1',
            'limit' => (int) ($q['limit'] ?? 50),
        ]);
        return Response::json(['entries' => $rows, 'kinds' => MemoryManager::KINDS]);
    }

    public function create(Request $request, array $params): Response
    {
        $id = (new MemoryManager())->remember($request->json(), self::actor($request));
        return Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function update(Request $request, array $params): Response
    {
        (new MemoryManager())->update((int) $params['id'], $request->json(), self::actor($request));
        return Response::json(['ok' => true]);
    }

    public function archive(Request $request, array $params): Response
    {
        (new MemoryManager())->archive((int) $params['id'], self::actor($request));
        return Response::json(['ok' => true]);
    }

    public function link(Request $request, array $params): Response
    {
        $in = $request->json();
        (new MemoryManager())->link((int) $params['id'], (int) ($in['to_id'] ?? 0), is_string($in['relation'] ?? null) ? $in['relation'] : 'related', self::actor($request));
        return Response::json(['ok' => true], 201);
    }

    /** Mostra cosa verrebbe recuperato per una richiesta (senza contare l'uso). */
    public function retrieve(Request $request, array $params): Response
    {
        $q = $request->query;
        $agent = isset($q['agent_id']) && ctype_digit((string) $q['agent_id']) ? (int) $q['agent_id'] : null;
        $project = isset($q['project_id']) && ctype_digit((string) $q['project_id']) ? (int) $q['project_id'] : null;
        $query = is_string($q['q'] ?? null) ? mb_substr($q['q'], 0, 500) : '';
        if ($query === '') {
            throw new HttpException(422, 'Indica una richiesta di esempio (q).', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['q' => 'Obbligatorio.']);
        }
        $r = (new MemoryManager())->retrieve($agent, $project, $query, (int) ($q['top_k'] ?? 6), (int) ($q['char_budget'] ?? 2500));
        $r['entries'] = array_map(static fn(array $e): array => [
            'id' => (int) $e['id'], 'scope' => $e['scope'], 'kind' => $e['kind'], 'title' => $e['title'], 'excerpt' => $e['excerpt'], 'score' => $e['score'] ?? null, 'importance' => (int) $e['importance'],
        ], $r['entries']);
        return Response::json($r);
    }
}
