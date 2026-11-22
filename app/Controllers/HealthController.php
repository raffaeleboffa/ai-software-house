<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Response;
use App\Services\AuthService;

final class HealthController
{
    public function show(Request $request, array $params): Response
    {
        $dbOk = false;
        try {
            $dbOk = (int) Database::fetchValue('SELECT 1') === 1;
        } catch (\Throwable $e) {
            Logger::exception($e, 'health', 'DATABASE_ERROR');
        }

        $body = ['status' => $dbOk ? 'ok' : 'degraded'];

        if ((new AuthService())->currentUser() !== null) {
            $pending = null;
            if ($dbOk) {
                try {
                    $pending = (new Migrator(BASE_PATH . '/database/migrations'))->pendingCount();
                } catch (\Throwable $e) {
                    Logger::exception($e, 'health', 'DATABASE_ERROR');
                }
            }
            $body['details'] = [
                'app' => Config::get('app.name'),
                'version' => Config::get('app.version'),
                'php' => PHP_VERSION,
                'database' => $dbOk,
                'pending_migrations' => $pending,
                'server_time_utc' => gmdate('c'),
            ];
        }
        return Response::json($body, $dbOk ? 200 : 503);
    }
}
