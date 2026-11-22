<?php
declare(strict_types=1);

namespace App\Core\Middleware;

use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;

final class CsrfMiddleware implements MiddlewareInterface
{
    public function handle(Request $request): ?Response
    {
        if (in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }
        if (!Csrf::verify($request->header('X-CSRF-Token'))) {
            Logger::warning('Token CSRF non valido', ['path' => $request->path, 'ip' => $request->ip], 'csrf', 'SECURITY_ERROR');
            throw new HttpException(403, 'Token CSRF non valido.', 'CSRF_INVALID', 'SECURITY_ERROR');
        }
        return null;
    }
}
