<?php
declare(strict_types=1);

namespace App\Core\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

final class RoleMiddleware implements MiddlewareInterface
{
    private const RANK = ['viewer' => 1, 'operator' => 2, 'admin' => 3];

    public function __construct(private readonly string $required)
    {
        if (!isset(self::RANK[$required])) {
            throw new \LogicException("Ruolo sconosciuto: {$required}");
        }
    }

    public function handle(Request $request): ?Response
    {
        $role = (string) ($request->attributes['user']['role'] ?? '');
        if ((self::RANK[$role] ?? 0) < self::RANK[$this->required]) {
            throw new HttpException(403, 'Permessi insufficienti.', 'FORBIDDEN', 'SECURITY_ERROR');
        }
        return null;
    }
}
