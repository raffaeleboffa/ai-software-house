<?php
declare(strict_types=1);

namespace App\Core;

/** Scrittura controllata di valori nel file .env (poi ricaricato in memoria). */
final class EnvFile
{
    /** @param array<string,string> $values */
    public static function set(array $values): void
    {
        $file = BASE_PATH . '/.env';
        $content = is_file($file) ? (string) file_get_contents($file) : (string) @file_get_contents(BASE_PATH . '/.env.example');
        foreach ($values as $k => $v) {
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $k) || preg_match('/[\x00-\x1f]/', $v)) {
                throw new \InvalidArgumentException("Valore .env non valido per {$k}");
            }
            $line = $k . '="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
            $re = '/^' . preg_quote($k, '/') . '=.*$/m';
            if (preg_match($re, $content)) {
                $content = (string) preg_replace_callback($re, static fn(): string => $line, $content);
            } else {
                $content = rtrim($content) . "\n" . $line . "\n";
            }
        }
        if (@file_put_contents($file, $content, LOCK_EX) === false) {
            throw new HttpException(500, 'Impossibile scrivere il file .env.', 'ENV_WRITE_FAILED', 'FILESYSTEM_ERROR');
        }
        Env::load($file);
    }
}
