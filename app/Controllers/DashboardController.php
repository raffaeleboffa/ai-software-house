<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Communication\CommunicationManager;
use App\Core\Request;
use App\Core\Response;
use App\Services\DashboardService;

final class DashboardController
{
    public function snapshot(Request $request, array $params): Response
    {
        return Response::json((new DashboardService())->snapshot());
    }

    /** Comunicazioni di tutti i progetti (Activity / Communications). */
    public function messages(Request $request, array $params): Response
    {
        $q = $request->query;
        $vis = is_string($q['visibility'] ?? null) ? $q['visibility'] : 'all';
        $project = isset($q['project_id']) && ctype_digit((string) $q['project_id']) ? (int) $q['project_id'] : null;
        return Response::json(['messages' => array_reverse((new CommunicationManager())->latest((int) ($q['limit'] ?? 40), $vis, $project))]);
    }
}
