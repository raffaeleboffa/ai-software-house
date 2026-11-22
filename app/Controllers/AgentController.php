<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Agents\AgentManager;
use App\Agents\AgentRepository;
use App\Agents\AgentRunner;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Providers\ProviderRepository;

final class AgentController
{
    private AgentRepository $repo;

    public function __construct()
    {
        $this->repo = new AgentRepository();
    }

    /** Dati di supporto ai form: ruoli, catalogo permessi, modelli attivi. */
    public function meta(Request $request, array $params): Response
    {
        $providers = new ProviderRepository();
        $models = [];
        foreach ($providers->providers() as $p) {
            foreach ($providers->models((int) $p['id']) as $m) {
                if ((int) $m['is_enabled'] === 1) {
                    $models[] = ['id' => (int) $m['id'], 'model_id' => $m['model_id'], 'purpose' => $m['purpose'], 'provider_id' => (int) $p['id']];
                }
            }
        }
        return Response::json(['roles' => $this->repo->roles(), 'permissions' => AgentManager::permissionCatalog(), 'models' => $models, 'purposes' => ['general', 'code', 'reasoning', 'fast']]);
    }

    public function index(Request $request, array $params): Response
    {
        return Response::json(['agents' => $this->repo->listWithStats()]);
    }

    public function show(Request $request, array $params): Response
    {
        $a = $this->repo->full((int) $params['id']) ?? throw new HttpException(404, 'Agente non trovato.', 'NOT_FOUND');
        $a['activity'] = $this->repo->recentActivity((int) $a['id'], 15);
        return Response::json(['agent' => $a]);
    }

    public function create(Request $request, array $params): Response
    {
        $id = (new AgentManager())->create($request->json(), (int) $request->attributes['user']['id']);
        return Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function update(Request $request, array $params): Response
    {
        (new AgentManager())->update((int) $params['id'], $request->json(), (int) $request->attributes['user']['id']);
        return Response::json(['ok' => true]);
    }

    public function seedDefaults(Request $request, array $params): Response
    {
        return Response::json(['ok' => true] + (new AgentManager())->seedDefaults((int) $request->attributes['user']['id']));
    }

    public function preview(Request $request, array $params): Response
    {
        $msg = is_string($request->query['message'] ?? null) ? trim($request->query['message']) : '';
        $project = isset($request->query['project_id']) && ctype_digit((string) $request->query['project_id']) ? (int) $request->query['project_id'] : null;
        return Response::json((new AgentRunner())->preview((int) $params['id'], $msg === '' ? '(richiesta di esempio)' : $msg, $project));
    }

    /** Esecuzione REALE dell'agente tramite coda, Rate Limiter e Provider Manager. */
    public function run(Request $request, array $params): Response
    {
        $in = $request->json();
        $project = isset($in['project_id']) && is_numeric($in['project_id']) && (int) $in['project_id'] > 0 ? (int) $in['project_id'] : null;
        session_write_close();
        @set_time_limit(1500);
        $r = (new AgentRunner())->run((int) $params['id'], is_string($in['message'] ?? null) ? $in['message'] : '', ['project_id' => $project]);
        return Response::json($r);
    }

    public function activity(Request $request, array $params): Response
    {
        $this->repo->full((int) $params['id']) ?? throw new HttpException(404, 'Agente non trovato.', 'NOT_FOUND');
        return Response::json(['activity' => $this->repo->recentActivity((int) $params['id'], (int) ($request->query['limit'] ?? 30))]);
    }
}
