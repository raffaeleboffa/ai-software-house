<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\Env;

/** Trova il bundle di certificati CA (utile su XAMPP/Windows, dove spesso non e' configurato). */
final class CaBundle
{
    public static function path(): ?string
    {
        $c = [Env::get('AI_CA_BUNDLE'), (string) ini_get('curl.cainfo'), (string) ini_get('openssl.cafile')];
        $ext = (string) ini_get('extension_dir');
        if ($ext !== '') {
            $c[] = dirname($ext) . '/extras/ssl/cacert.pem';
        }
        $bin = dirname(PHP_BINARY);
        $c[] = $bin . '/extras/ssl/cacert.pem';
        $c[] = $bin . '/curl-ca-bundle.crt';
        $c[] = dirname($bin) . '/bin/curl-ca-bundle.crt';
        foreach ($c as $p) {
            if (is_string($p) && $p !== '' && is_file($p) && is_readable($p)) {
                return $p;
            }
        }
        return null;
    }
}
