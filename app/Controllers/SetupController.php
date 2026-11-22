<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\SetupService;

final class SetupController
{
    private static function isLocal(Request $r): bool
    {
        return in_array($r->ip, ['127.0.0.1', '::1'], true);
    }

    public function status(Request $request, array $params): Response
    {
        $svc = new SetupService();
        $st = $svc->state();
        $installed = $st['state'] === 'installed';
        return Response::json([
            'installed' => $installed,
            'state' => $st['state'],
            'db_error' => $installed ? null : $st['error'],
            'local' => self::isLocal($request),
            'requirements' => $installed ? [] : $svc->requirements(),
            'csrf_token' => Csrf::token(),
        ]);
    }

    /** Ricollega l'app a un database gia' installato (senza creare utenti). */
    public function connect(Request $request, array $params): Response
    {
        if (!self::isLocal($request)) {
            Logger::warning('Collegamento database da indirizzo non locale', ['ip' => $request->ip], 'setup', 'SECURITY_ERROR');
            throw new HttpException(403, 'L\'operazione e\' consentita solo da localhost.', 'SETUP_LOCAL_ONLY', 'SECURITY_ERROR');
        }
        return Response::json(['ok' => true] + (new SetupService())->connectExisting($request->json()));
    }

    public function install(Request $request, array $params): Response
    {
        if (!self::isLocal($request)) {
            Logger::warning('Setup da indirizzo non locale', ['ip' => $request->ip], 'setup', 'SECURITY_ERROR');
            throw new HttpException(403, 'L\'installazione e\' consentita solo da localhost.', 'SETUP_LOCAL_ONLY', 'SECURITY_ERROR');
        }
        $result = (new SetupService())->install($request->json());
        return Response::json(['ok' => true] + $result, 201);
    }
}
