<?php
declare(strict_types=1);

namespace App\Workspace;

/** Controlli prima di promuovere un file dallo staging al workspace. Nessun codice viene eseguito. */
final class FileValidator
{
    public const MAX_FILE_BYTES = 524288;

    /** @return list<string> errori (vuoto = valido) */
    public static function check(string $path, string $content, bool $strict = true): array
    {
        $errors = [];
        if (strlen($content) > self::MAX_FILE_BYTES) {
            $errors[] = 'File troppo grande (max ' . intdiv(self::MAX_FILE_BYTES, 1024) . ' KB): suddividilo in piu\' file.';
        }
        if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            $errors[] = 'Il contenuto non e\' testo UTF-8 valido.';
            return $errors;
        }
        $ext = PathGuard::extension($path);
        if ($ext === 'php' && function_exists('token_get_all')) {
            try {
                token_get_all($content, TOKEN_PARSE); // analisi sintattica senza eseguire nulla
            } catch (\ParseError $e) {
                $errors[] = 'Errore di sintassi PHP alla riga ' . $e->getLine() . ': ' . $e->getMessage();
            }
        } elseif ($ext === 'json') {
            json_decode($content);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $errors[] = 'JSON non valido: ' . json_last_error_msg() . '.';
            }
        }
        if ($strict && self::looksIncomplete($content)) {
            $errors[] = 'Il file contiene segnaposto di omissione (es. "// ... resto del codice"): consegna il contenuto completo oppure usa una PATCH.';
        }
        return $errors;
    }

    /** Commenti che sostituiscono codice mancante. */
    public static function looksIncomplete(string $content): bool
    {
        foreach (explode("\n", $content) as $line) {
            $l = ltrim($line);
            if ($l === '' || !(str_starts_with($l, '//') || str_starts_with($l, '#') || str_starts_with($l, '*') || str_starts_with($l, '/*') || str_starts_with($l, '<!--'))) {
                continue;
            }
            if (preg_match('/(resto del (codice|file)|rest of (the )?(code|file)|codice (invariato|precedente|esistente)|(unchanged|existing|previous) code|same as before|come prima)/i', $l) === 1) {
                return true;
            }
        }
        return false;
    }
}
