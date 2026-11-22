<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Config;
use App\Core\Database;

final class LoginThrottle
{
    private int $max;
    private int $window;

    public function __construct()
    {
        $this->max = max(1, (int) Config::get('security.login.max_attempts', 5));
        $this->window = max(60, (int) Config::get('security.login.window_seconds', 900));
    }

    public function windowSeconds(): int
    {
        return $this->window;
    }

    private static function key(string $login): string
    {
        return mb_substr(mb_strtolower(trim($login)), 0, 190);
    }

    private function since(): string
    {
        return gmdate('Y-m-d H:i:s', time() - $this->window);
    }

    public function isLocked(string $ip, string $login): bool
    {
        $pair = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND login = ? AND succeeded = 0 AND attempted_at >= ?',
            [$ip, self::key($login), $this->since()]
        );
        if ($pair >= $this->max) {
            return true;
        }
        $perIp = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND succeeded = 0 AND attempted_at >= ?',
            [$ip, $this->since()]
        );
        return $perIp >= $this->max * 4;
    }

    public function recordFailure(string $ip, string $login): void
    {
        Database::execute('INSERT INTO login_attempts (ip, login, succeeded) VALUES (?, ?, 0)', [$ip, self::key($login)]);
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM login_attempts WHERE attempted_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
        }
    }

    public function clear(string $ip, string $login): void
    {
        Database::execute('DELETE FROM login_attempts WHERE ip = ? AND login = ?', [$ip, self::key($login)]);
    }
}
