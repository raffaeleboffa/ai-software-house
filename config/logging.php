<?php
declare(strict_types=1);

use App\Core\Env;

return [
    'level'    => Env::get('LOG_LEVEL', 'info'),
    'file_dir' => BASE_PATH . '/storage/logs',
];
