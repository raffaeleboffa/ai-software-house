<?php
declare(strict_types=1);

namespace App\Core;

/** CSV per Excel italiano: separatore ';', UTF-8 con BOM, protezione dalle formule. */
final class Csv
{
    /**
     * @param list<string> $headers
     * @param list<list<mixed>> $rows
     */
    public static function encode(array $headers, array $rows, string $delim = ';'): string
    {
        $out = "\xEF\xBB\xBF" . self::line($headers, $delim);
        foreach ($rows as $r) {
            $out .= self::line($r, $delim);
        }
        return $out;
    }

    /** @param list<mixed> $cells */
    private static function line(array $cells, string $delim): string
    {
        return implode($delim, array_map(static fn(mixed $c): string => self::cell($c, $delim), $cells)) . "\r\n";
    }

    private static function cell(mixed $v, string $delim): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_array($v)) {
            $v = json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        $s = (string) $v;
        // Un testo che inizia con = + @ (o - non numerico) verrebbe interpretato da Excel come formula.
        if (is_string($v) && $s !== '' && (preg_match('/^[=+@\t\r]/', $s) === 1 || ($s[0] === '-' && !is_numeric($s)))) {
            $s = "'" . $s;
        }
        if (strpbrk($s, $delim . "\"\r\n") !== false) {
            $s = '"' . str_replace('"', '""', $s) . '"';
        }
        return $s;
    }
}
