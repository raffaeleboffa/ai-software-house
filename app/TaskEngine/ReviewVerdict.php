<?php
declare(strict_types=1);

namespace App\TaskEngine;

final class ReviewVerdict
{
    /** @return 'APPROVED'|'CHANGES'|null null = esito non riconoscibile */
    public static function parse(string $text): ?string
    {
        if (preg_match('/ESITO\s*:?\s*\**\s*(APPROVATO|MODIFICHE\s+RICHIESTE)/iu', $text, $m, PREG_OFFSET_CAPTURE) !== 1 || $m[0][1] > 300) {
            return null;
        }
        return mb_strtoupper(preg_replace('/\s+/', ' ', $m[1][0])) === 'APPROVATO' ? 'APPROVED' : 'CHANGES';
    }

    /** Testo della sezione "Rilievi bloccanti" (null se la sezione non c'e'). */
    public static function blockingSection(string $text): ?string
    {
        if (preg_match('/^[ \t]*(?:#{1,6}[ \t]*|\*\*[ \t]*)?Rilievi[ \t]+bloccanti[^\n]*\n(.*?)(?=^[ \t]*(?:#{1,6}[ \t]|\*\*[ \t]*(?:Rilievi|Punti))|\z)/imsu', $text, $m) !== 1) {
            return null;
        }
        return trim($m[1]);
    }

    /** Numero di rilievi bloccanti elencati (null se la sezione manca: esito non verificabile). */
    public static function blockingCount(string $text): ?int
    {
        $s = self::blockingSection($text);
        if ($s === null) {
            return null;
        }
        return preg_match_all('/^[ \t]*(?:\d+[.)]|[-*\x{2022}])[ \t]+\S/mu', $s);
    }
}
