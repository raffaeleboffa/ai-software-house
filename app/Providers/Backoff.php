<?php
declare(strict_types=1);

namespace App\Providers;

final class Backoff
{
    /**
     * Exponential backoff con "equal jitter": meta' fissa + meta' casuale.
     * Se il provider ha indicato Retry-After, non si attende mai meno di quello.
     *
     * @return float secondi
     */
    public static function delay(int $attempt, int $baseSeconds, int $maxSeconds, ?int $retryAfter = null, ?float $rand01 = null): float
    {
        $attempt = max(1, $attempt);
        $exp = min((float) $maxSeconds, $baseSeconds * (2 ** ($attempt - 1)));
        $r = $rand01 ?? (random_int(0, 1_000_000) / 1_000_000);
        $delay = $exp / 2 + $r * ($exp / 2);
        return $retryAfter !== null ? max($delay, (float) $retryAfter) : $delay;
    }
}
