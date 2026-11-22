<?php
declare(strict_types=1);

namespace App\Workers;

use App\Core\Env;

/** Trova l'eseguibile PHP da riga di comando (php.exe di XAMPP) partendo dal PHP che gira sotto Apache. */
final class PhpLocator
{
    public static function cli(): ?string
    {
        $c = [Env::get('PHP_CLI_PATH')];
        if (PHP_SAPI === 'cli') {
            $c[] = PHP_BINARY;
        }
        $ext = (string) ini_get('extension_dir');
        if ($ext !== '') {
            $c[] = dirname($ext) . '/php.exe';
            $c[] = dirname($ext) . '/php';
        }
        $c[] = dirname(PHP_BINARY) . '/php.exe';
        $c[] = dirname(PHP_BINARY) . '/php';
        $c[] = '/usr/bin/php';
        foreach ($c as $p) {
            if (is_string($p) && $p !== '' && is_file($p)) {
                return $p;
            }
        }
        return null;
    }
}
