<?php
declare(strict_types=1);

namespace App\Core;

final class Env
{
    /** @var array<string,string> */
    private static array $vars = [];

    public static function load(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        self::$vars = array_merge(self::$vars, self::parse((string) file_get_contents($file)));
    }

    /** @return array<string,string> */
    public static function parse(string $content): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }
            $out[$key] = self::parseValue(trim(substr($line, $pos + 1)));
        }
        return $out;
    }

    private static function parseValue(string $v): string
    {
        if ($v === '') {
            return '';
        }
        $q = $v[0];
        if ($q === '"' || $q === "'") {
            $end = strrpos($v, $q);
            if ($end !== false && $end > 0) {
                $inner = substr($v, 1, $end - 1);
                return $q === '"' ? stripcslashes($inner) : $inner;
            }
        }
        $hash = strpos($v, ' #');
        return $hash === false ? $v : rtrim(substr($v, 0, $hash));
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $real = getenv($key);
        if ($real !== false) {
            return $real;
        }
        return self::$vars[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        if ($v === null || $v === '') {
            return $default;
        }
        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);
        return ($v !== null && preg_match('/^-?\d+$/', $v)) ? (int) $v : $default;
    }
}
