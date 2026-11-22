<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\MonitorService;

final class MonitorController
{
    public function snapshot(Request $request, array $params): Response
    {
        return Response::json((new MonitorService())->snapshot());
    }

    public function requests(Request $request, array $params): Response
    {
        $status = $request->query['status'] ?? null;
        $limit = min(100, max(1, (int) ($request->query['limit'] ?? 25)));
        $where = '';
        $args = [];
        if (is_string($status) && in_array($status, ['QUEUED', 'RUNNING', 'COMPLETED', 'FAILED', 'CANCELLED'], true)) {
            $where = 'WHERE r.status = ?';
            $args[] = $status;
        }
        $rows = Database::fetchAll(
            "SELECT r.id, r.status, r.completion_status, r.priority, r.purpose, r.attempts, r.agent_id, r.project_id, r.task_id,
                    r.estimated_input_tokens, r.input_tokens, r.output_tokens, r.exec_ms, r.wait_ms, r.error_category, r.error_code,
                    r.error_message, r.queued_at, r.finished_at, m.model_id
             FROM ai_requests r LEFT JOIN provider_models m ON m.id = r.model_row_id {$where} ORDER BY r.id DESC LIMIT {$limit}",
            $args
        );
        return Response::json(['requests' => $rows]);
    }

    public function request(Request $request, array $params): Response
    {
        $id = (int) $params['id'];
        $row = Database::fetchOne('SELECT * FROM ai_requests WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Richiesta non trovata.', 'NOT_FOUND');
        $row['attempts_log'] = Database::fetchAll('SELECT * FROM ai_request_attempts WHERE request_id = ? ORDER BY attempt_no', [$id]);
        return Response::json(['request' => $row]);
    }
}
