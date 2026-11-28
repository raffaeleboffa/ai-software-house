<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Communication\CommunicationManager;
use App\Core\Request;
use App\Core\Response;
use App\Orchestrator\EventManager;
use App\Orchestrator\ProjectService;

final class ProjectController
{
    private ProjectService $svc;

    public function __construct()
    {
        $this->svc = new ProjectService();
    }

    private static function uid(Request $r): int
    {
        return (int) $r->attributes['user']['id'];
    }

    public function index(Request $request, array $params): Response
    {
        return Response::json(['projects' => $this->svc->listAll()]);
    }

    public function create(Request $request, array $params): Response
    {
        $in = $request->json();
        $id = $this->svc->create(is_string($in['name'] ?? null) ? $in['name'] : '', is_string($in['brief'] ?? null) ? $in['brief'] : '', self::uid($request));
        return Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function show(Request $request, array $params): Response
    {
        return Response::json($this->svc->detail((int) $params['id']));
    }

    public function approve(Request $request, array $params): Response
    {
        $this->svc->approve((int) $params['id'], self::uid($request));
        return Response::json(['ok' => true]);
    }

    public function pause(Request $request, array $params): Response
    {
        $this->svc->pause((int) $params['id']);
        return Response::json(['ok' => true]);
    }

    public function resume(Request $request, array $params): Response
    {
        $this->svc->resume((int) $params['id']);
        return Response::json(['ok' => true]);
    }

    public function cancel(Request $request, array $params): Response
    {
        $this->svc->cancel((int) $params['id']);
        return Response::json(['ok' => true]);
    }

    public function delete(Request $request, array $params): Response
    {
        $name = $this->svc->delete((int) $params['id']);
        return Response::json(['ok' => true, 'deleted' => $name]);
    }

    public function chat(Request $request, array $params): Response
    {
        $in = $request->json();
        @set_time_limit(1500);
        $r = $this->svc->chat((int) $params['id'], self::uid($request), is_string($in['message'] ?? null) ? $in['message'] : '');
        return Response::json(['ok' => true, 'request' => $r['request']]);
    }

    public function messages(Request $request, array $params): Response
    {
        $q = $request->query;
        $vis = is_string($q['visibility'] ?? null) ? $q['visibility'] : 'all';
        return Response::json(['messages' => (new CommunicationManager())->forProject((int) $params['id'], $vis, (int) ($q['after'] ?? 0), (int) ($q['limit'] ?? 100))]);
    }

    public function events(Request $request, array $params): Response
    {
        return Response::json(['events' => array_reverse((new EventManager())->latest((int) ($request->query['limit'] ?? 40), (int) $params['id']))]);
    }

    public function reopen(Request $request, array $params): Response
    {
        $this->svc->reopen((int) $params['id']);
        return Response::json(['ok' => true]);
    }

    /** Richiesta di modifica al Project Manager (anche a progetto concluso). */
    public function changeRequest(Request $request, array $params): Response
    {
        $in = $request->json();
        @set_time_limit(1500);
        $r = (new \App\Orchestrator\ChangeRequestService())->request((int) $params['id'], self::uid($request), is_string($in['message'] ?? null) ? $in['message'] : '');
        return Response::json(['ok' => true] + $r);
    }

    public function proposals(Request $request, array $params): Response
    {
        $this->svc->get((int) $params['id']);
        return Response::json(['proposals' => (new \App\Orchestrator\ChangeRequestService())->list((int) $params['id'])]);
    }

    public function approveProposal(Request $request, array $params): Response
    {
        return Response::json(['ok' => true, 'created' => (new \App\Orchestrator\ChangeRequestService())->approve((int) $params['id'], self::uid($request))]);
    }

    public function rejectProposal(Request $request, array $params): Response
    {
        (new \App\Orchestrator\ChangeRequestService())->reject((int) $params['id'], self::uid($request));
        return Response::json(['ok' => true]);
    }
}
