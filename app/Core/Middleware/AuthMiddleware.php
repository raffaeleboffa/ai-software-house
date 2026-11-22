<?php
declare(strict_types=1);

namespace App\Core\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AuthService;

final class AuthMiddleware implements MiddlewareInterface
{
    public function handle(Request $request): ?Response
    {
        $user = (new AuthService())->currentUser();
        if ($user === null) {
            throw new HttpException(401, 'Autenticazione richiesta.', 'UNAUTHENTICATED', 'SECURITY_ERROR');
        }
        $request->attributes['user'] = $user;
        return null;
    }
}
