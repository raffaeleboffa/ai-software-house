<?php
declare(strict_types=1);

namespace App\Core;

final class View
{
    public static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string,mixed> $vars */
    public static function render(string $name, array $vars = []): string
    {
        $file = BASE_PATH . '/app/Views/' . $name . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Vista non trovata: {$name}");
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    /** @param array<string,mixed> $vars */
    public static function page(string $name, array $vars = []): string
    {
        $vars['base'] = (string) Config::get('app.link_base', '');
        $vars['content'] = self::render($name, $vars);
        return self::render('layout', $vars);
    }
}
