<?php
declare(strict_types=1);

namespace App\Core;

final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $cfg = (array) Config::get('security.session');

        $secure = match (strtolower((string) $cfg['secure'])) {
            'true', '1' => true,
            'false', '0' => false,
            default => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        };

        $path = (string) $cfg['save_path'];
        if (!is_dir($path)) {
            @mkdir($path, 0700, true);
        }
        if (is_dir($path) && is_writable($path)) {
            session_save_path($path);
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_name((string) $cfg['name']);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        $now = time();
        $created = (int) ($_SESSION['_created'] ?? $now);
        $last = (int) ($_SESSION['_last'] ?? $now);
        if ($now - $created > (int) $cfg['absolute_timeout'] || $now - $last > (int) $cfg['idle_timeout']) {
            self::invalidate();
            $created = $now;
        }
        $_SESSION['_created'] = $created;
        $_SESSION['_last'] = $now;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::start();
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        self::start();
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        self::start();
        unset($_SESSION[$key]);
    }

    public static function regenerate(): void
    {
        self::start();
        session_regenerate_id(true);
    }

    /** Svuota la sessione e ne assegna una nuova (logout, scadenza). */
    public static function invalidate(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }
}
