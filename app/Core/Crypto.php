<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Cifratura a riposo delle API key (AES-256-GCM con OpenSSL, attivo di default in XAMPP).
 * La chiave APP_KEY vive in .env: se la perdi, le API key salvate non sono recuperabili
 * e vanno reinserite.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    private static function assertAvailable(): void
    {
        if (!function_exists('openssl_encrypt') || !in_array(self::CIPHER, openssl_get_cipher_methods(), true)) {
            throw new \RuntimeException('Estensione openssl non disponibile: abilitala in php.ini (extension=openssl).');
        }
    }

    public static function key(): string
    {
        self::assertAvailable();
        $v = Env::get('APP_KEY');
        if ($v === null || $v === '') {
            EnvFile::set(['APP_KEY' => 'base64:' . base64_encode(random_bytes(32))]);
            $v = Env::get('APP_KEY');
        }
        $raw = (is_string($v) && str_starts_with($v, 'base64:')) ? base64_decode(substr($v, 7), true) : false;
        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException('APP_KEY non valida in .env (attesi 32 byte in base64).');
        }
        return $raw;
    }

    public static function encrypt(string $plain, ?string $key = null): string
    {
        self::assertAvailable();
        $key ??= self::key();
        $iv = random_bytes(self::IV_LEN);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);
        if ($cipher === false) {
            throw new \RuntimeException('Cifratura fallita.');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $payload, ?string $key = null): string
    {
        self::assertAvailable();
        $key ??= self::key();
        $bin = base64_decode($payload, true);
        if ($bin === false || strlen($bin) <= self::IV_LEN + self::TAG_LEN) {
            throw new \RuntimeException('Dato cifrato non valido.');
        }
        $iv = substr($bin, 0, self::IV_LEN);
        $tag = substr($bin, self::IV_LEN, self::TAG_LEN);
        $plain = openssl_decrypt(substr($bin, self::IV_LEN + self::TAG_LEN), self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new \RuntimeException('Decifratura fallita (APP_KEY cambiata?).');
        }
        return $plain;
    }
}
