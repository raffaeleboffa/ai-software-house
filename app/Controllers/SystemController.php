<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Response;
use App\Providers\CaBundle;
use App\Workers\PhpLocator;

final class SystemController
{
    /** Applica le migrazioni database in attesa (aggiornamenti del progetto). Solo admin. */
    public function migrate(Request $request, array $params): Response
    {
        session_write_close();
        try {
            $done = (new Migrator(BASE_PATH . '/database/migrations'))->migrate();
        } catch (\Throwable $e) {
            $ref = Logger::exception($e, 'migrator', 'DATABASE_ERROR', [], 'critical');
            throw new HttpException(500, 'Migrazione non riuscita: ' . $e->getMessage(), 'MIGRATION_FAILED', 'DATABASE_ERROR', [], ['ref' => $ref]);
        }
        Logger::info('Migrazioni applicate da browser', ['migrations' => $done, 'user_id' => $request->attributes['user']['id']], 'migrator', 'DATABASE_ERROR');
        return Response::json(['ok' => true, 'applied' => $done]);
    }

    /** Diagnostica dell'ambiente: aiuta a capire perche' qualcosa non funziona. Solo admin. */
    public function info(Request $request, array $params): Response
    {
        $pending = null;
        try {
            $pending = (new Migrator(BASE_PATH . '/database/migrations'))->pendingCount();
        } catch (\Throwable) {
        }
        $dbVersion = null;
        try {
            $dbVersion = (string) Database::fetchValue('SELECT VERSION()');
        } catch (\Throwable) {
        }
        $env = BASE_PATH . '/.env';
        return Response::json([
            'app' => Config::get('app.name'), 'version' => Config::get('app.version'),
            'php' => PHP_VERSION, 'php_sapi' => PHP_SAPI, 'os' => PHP_OS_FAMILY,
            'max_execution_time' => (int) ini_get('max_execution_time'),
            'database' => ['version' => $dbVersion, 'name' => Config::get('database.name'), 'host' => Config::get('database.host')],
            'pending_migrations' => $pending,
            'extensions' => ['openssl' => extension_loaded('openssl'), 'curl' => extension_loaded('curl'), 'mbstring' => extension_loaded('mbstring'), 'pdo_mysql' => extension_loaded('pdo_mysql')],
            'php_cli' => PhpLocator::cli(),
            'ca_bundle' => CaBundle::path(),
            'app_key_set' => (string) Env::get('APP_KEY', '') !== '',
            'writable' => ['env' => is_file($env) ? is_writable($env) : is_writable(BASE_PATH), 'storage' => is_writable(BASE_PATH . '/storage')],
            'ai' => ['stream' => Config::get('ai.stream'), 'max_total_seconds' => Config::get('ai.max_total_seconds')],
            'server_time_utc' => gmdate('c'),
        ]);
    }

    /** Ultimi log di sistema, filtrabili per livello minimo. Solo admin. */
    public function logs(Request $request, array $params): Response
    {
        $order = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3, 'critical' => 4];
        $min = is_string($request->query['level'] ?? null) && isset($order[$request->query['level']]) ? $request->query['level'] : 'warning';
        $levels = array_keys(array_filter($order, static fn(int $v): bool => $v >= $order[$min]));
        $in = implode(',', array_fill(0, count($levels), '?'));
        $rows = Database::fetchAll(
            "SELECT id, ref, level, category, component, message, project_id, task_id, agent_id, created_at FROM system_logs WHERE level IN ({$in}) ORDER BY id DESC LIMIT 100",
            $levels
        );
        return Response::json(['logs' => $rows]);
    }

    public function logDetail(Request $request, array $params): Response
    {
        $row = Database::fetchOne('SELECT * FROM system_logs WHERE id = ?', [(int) $params['id']]) ?? throw new HttpException(404, 'Voce di log non trovata.', 'NOT_FOUND');
        return Response::json(['log' => $row]);
    }
}
