<?php
declare(strict_types=1);

// Server integrato di PHP (sviluppo): lascia servire i file statici esistenti.
if (PHP_SAPI === 'cli-server') {
    $p = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($p !== '/' && is_file(__DIR__ . $p)) {
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\ErrorHandler;
use App\Core\Request;
use App\Core\Router;

try {
    $request = Request::fromGlobals();
    $router = new Router();
    (require BASE_PATH . '/routes/api.php')($router);
    $response = $router->dispatch($request);
} catch (Throwable $e) {
    $response = ErrorHandler::toResponse($e);
}

$response->withSecurityHeaders()->send();
