<?php
declare(strict_types=1);

namespace App\Core\Middleware;

use App\Core\Request;
use App\Core\Response;

interface MiddlewareInterface
{
    /** Restituisce una Response per interrompere la catena, oppure null per proseguire. */
    public function handle(Request $request): ?Response;
}
