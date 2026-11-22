<?php
declare(strict_types=1);

namespace App\Workspace;

/** Normalizza e valida i percorsi dei file del workspace. Pura. Nessun percorso puo' uscire dal progetto. */
final class PathGuard
{
    public const EXTENSIONS = ['php', 'js', 'mjs', 'css', 'html', 'htm', 'json', 'md', 'txt', 'sql', 'xml', 'yml', 'yaml', 'csv', 'svg'];
    private const NAMES = ['README', 'LICENSE', '.gitignore', '.env.example'];
    private const RESERVED = ['con', 'prn', 'aux', 'nul', 'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8', 'com9', 'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9'];

    /** @throws \InvalidArgumentException con un messaggio in italiano */
    public static function normalize(string $path): string
    {
        $p = str_replace('\\', '/', trim($path));
        if ($p === '' || strlen($p) > 200) {
            throw new \InvalidArgumentException('Percorso vuoto o troppo lungo (max 200 caratteri).');
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $p) === 1) {
            throw new \InvalidArgumentException('Il percorso contiene caratteri di controllo.');
        }
        if ($p[0] === '/' || preg_match('/^[A-Za-z]:/', $p) === 1) {
            throw new \InvalidArgumentException('Il percorso deve essere relativo alla radice del progetto (niente "/" iniziale o lettera di unita\').');
        }
        $segments = explode('/', $p);
        if (count($segments) > 12) {
            throw new \InvalidArgumentException('Percorso troppo profondo (max 12 livelli).');
        }
        foreach ($segments as $i => $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new \InvalidArgumentException('Percorso non valido: segmenti vuoti, "." o ".." non ammessi.');
            }
            if (strlen($seg) > 80 || preg_match('/^[A-Za-z0-9._-]+$/', $seg) !== 1) {
                throw new \InvalidArgumentException("Nome non ammesso \"{$seg}\": usa solo lettere, numeri, punto, trattino e underscore (max 80 caratteri).");
            }
            if (str_ends_with($seg, '.')) {
                throw new \InvalidArgumentException("Il nome \"{$seg}\" non puo' terminare con un punto.");
            }
            if ($seg[0] === '.' && !in_array($seg, self::NAMES, true)) {
                throw new \InvalidArgumentException("I nomi nascosti non sono ammessi (\"{$seg}\"): file come .htaccess non possono essere scritti.");
            }
            if (in_array(strtolower(explode('.', $seg)[0]), self::RESERVED, true)) {
                throw new \InvalidArgumentException("\"{$seg}\" e' un nome riservato di Windows.");
            }
        }
        $name = end($segments);
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($name, self::NAMES, true) && !in_array($ext, self::EXTENSIONS, true)) {
            throw new \InvalidArgumentException('Estensione non ammessa. Tipi di file consentiti: ' . implode(', ', self::EXTENSIONS) . '.');
        }
        return implode('/', $segments);
    }

    public static function extension(string $path): string
    {
        return strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    }
}
