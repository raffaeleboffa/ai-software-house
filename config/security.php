<?php
declare(strict_types=1);

use App\Core\Env;

return [
    'session' => [
        'name'             => Env::get('SESSION_NAME', 'aish_sid'),
        'idle_timeout'     => Env::int('SESSION_IDLE_TIMEOUT', 7200),
        'absolute_timeout' => Env::int('SESSION_ABSOLUTE_TIMEOUT', 43200),
        'secure'           => Env::get('SESSION_SECURE', 'auto'),
        'save_path'        => BASE_PATH . '/storage/sessions',
    ],
    'login' => [
        'max_attempts'   => Env::int('LOGIN_MAX_ATTEMPTS', 5),
        'window_seconds' => Env::int('LOGIN_WINDOW_SECONDS', 900),
    ],
    'password_min_length' => 12,
];
