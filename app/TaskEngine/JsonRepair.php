<?php
declare(strict_types=1);

namespace App\TaskEngine;

/**
 * Ripara gli errori tipici dei modelli nel JSON (virgole finali, commenti, a capo nelle stringhe, virgolette non
 * escapate, virgole mancanti, True/False/None, virgolette tipografiche). Pura.
 * NON inventa contenuto: se il JSON e' troncato lo segnala (truncated = true) invece di "completarlo" in silenzio.
 */
final class JsonRepair
{
    /** @return array{json:string,repairs:list<string>,truncated:bool} */
    public static function repair(string $s): array
    {
        $s = (string) preg_replace('/^\xEF\xBB\xBF/', '', $s);
        $n = strlen($s);
        $out = '';
        $repairs = [];
        $note = static function (string $r) use (&$repairs): void {
            if (!in_array($r, $repairs, true)) {
                $repairs[] = $r;
            }
        };
        $stack = [];
        $inStr = false;
        $smart = false;
        $i = 0;

        while ($i < $n) {
            $c = $s[$i];

            if ($inStr) {
                if ($smart && substr($s, $i, 3) === "\xE2\x80\x9D") {
                    $inStr = false;
                    $smart = false;
                    $out .= '"';
                    $i += 3;
                    self::commaIfNeeded($s, $i, $out, $note);
                    continue;
                }
                if ($c === '\\') {
                    $nx = $s[$i + 1] ?? '';
                    if ($nx !== '' && strpos('"\\/bfnrtu', $nx) !== false) {
                        $out .= $c . $nx;
                        $i += 2;
                        continue;
                    }
                    if ($nx === "'") {
                        $out .= "'";
                        $i += 2;
                        $note('escape non valido corretto');
                        continue;
                    }
                    $out .= '\\\\';
                    $i++;
                    $note('backslash non valido corretto');
                    continue;
                }
                if ($c === '"') {
                    // Terminatore vero oppure virgolette interne non escapate? Si guarda cosa segue.
                    if (preg_match('/\s*(?:[,}\]:]|"[A-Za-z_][A-Za-z0-9_]*"\s*:|\z)/A', $s, $m, 0, $i + 1) === 1) {
                        $inStr = false;
                        $out .= '"';
                        $i++;
                        self::commaIfNeeded($s, $i, $out, $note);
                    } else {
                        $out .= '\\"';
                        $i++;
                        $note('virgolette interne alle stringhe protette con escape');
                    }
                    continue;
                }
                $o = ord($c);
                if ($o < 0x20) {
                    $out .= match ($c) {
                        "\n" => '\\n', "\r" => '\\r', "\t" => '\\t',
                        default => sprintf('\\u%04x', $o),
                    };
                    $i++;
                    $note('a capo e tabulazioni dentro le stringhe sostituiti con escape');
                    continue;
                }
                $out .= $c;
                $i++;
                continue;
            }

            if ($c === '"') {
                $inStr = true;
                $out .= $c;
                $i++;
                continue;
            }
            if (substr($s, $i, 3) === "\xE2\x80\x9C" || substr($s, $i, 3) === "\xE2\x80\x9D") {
                $inStr = true;
                $smart = true;
                $out .= '"';
                $i += 3;
                $note('virgolette tipografiche sostituite');
                continue;
            }
            if ($c === '/' && ($s[$i + 1] ?? '') === '/') {
                while ($i < $n && $s[$i] !== "\n") {
                    $i++;
                }
                $note('commenti rimossi');
                continue;
            }
            if ($c === '/' && ($s[$i + 1] ?? '') === '*') {
                $end = strpos($s, '*/', $i + 2);
                $i = $end === false ? $n : $end + 2;
                $note('commenti rimossi');
                continue;
            }
            if ($c === ',') {
                $j = $i + 1;
                while ($j < $n && ctype_space($s[$j])) {
                    $j++;
                }
                if ($j < $n && ($s[$j] === '}' || $s[$j] === ']')) {
                    $i++;
                    $note('virgole finali rimosse');
                    continue;
                }
            }
            if ($c === '{' || $c === '[') {
                $stack[] = $c;
            } elseif (($c === '}' || $c === ']') && $stack !== []) {
                array_pop($stack);
                $out .= $c;
                $i++;
                self::commaIfNeeded($s, $i, $out, $note);
                continue;
            }
            if (ctype_alpha($c)) {
                $j = $i;
                while ($j < $n && (ctype_alnum($s[$j]) || $s[$j] === '_')) {
                    $j++;
                }
                $id = substr($s, $i, $j - $i);
                $map = ['True' => 'true', 'False' => 'false', 'None' => 'null', 'NULL' => 'null'];
                if (isset($map[$id])) {
                    $note('valori True/False/None convertiti');
                    $id = $map[$id];
                }
                $out .= $id;
                $i = $j;
                continue;
            }
            $out .= $c;
            $i++;
        }

        $truncated = false;
        if ($inStr) {
            $out .= '"';
            $truncated = true;
        }
        if ($stack !== []) {
            $truncated = true;
            $out = (string) preg_replace('/[,:\s]+$/', '', $out);
            foreach (array_reverse($stack) as $o) {
                $out .= $o === '{' ? '}' : ']';
            }
        }
        return ['json' => $out, 'repairs' => $repairs, 'truncated' => $truncated];
    }

    /** Dopo una stringa o una parentesi chiusa, se segue subito un altro valore/chiave manca una virgola. */
    private static function commaIfNeeded(string $s, int $i, string &$out, callable $note): void
    {
        $n = strlen($s);
        $j = $i;
        while ($j < $n && ctype_space($s[$j])) {
            $j++;
        }
        if ($j < $n && ($s[$j] === '"' || $s[$j] === '{' || $s[$j] === '[') && !str_ends_with($out, ',')) {
            $out .= ',';
            $note('virgole mancanti aggiunte');
        }
    }
}
