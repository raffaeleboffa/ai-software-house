<?php
declare(strict_types=1);

namespace App\Providers;

final class TokenEstimator
{
    /** Stima prudente (~3.2 caratteri/token + overhead per messaggio). Non e' un conteggio esatto. */
    public static function estimateText(string $text): int
    {
        return (int) ceil(mb_strlen($text) / 3.2);
    }

    /** @param list<array{role:string,content:string}> $messages */
    public static function estimateMessages(array $messages): int
    {
        $t = 3;
        foreach ($messages as $m) {
            $t += 4 + self::estimateText((string) ($m['content'] ?? ''));
        }
        return $t;
    }
}
