<?php
declare(strict_types=1);

use App\Core\Env;

return [
    'name'           => Env::get('APP_NAME', 'AI Software House'),
    'env'            => Env::get('APP_ENV', 'production'),
    'debug'          => Env::bool('APP_DEBUG', false),
    'url'            => Env::get('APP_URL', 'http://localhost:8080'),
    'base_path'      => rtrim((string) Env::get('APP_BASE_PATH', ''), '/'),
    'timezone'       => Env::get('APP_TIMEZONE', 'UTC'),
    'version'        => '0.8.1',
    'max_body_bytes' => 1048576,
];
