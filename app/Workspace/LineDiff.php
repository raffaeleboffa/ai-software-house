<?php
declare(strict_types=1);

namespace App\Workspace;

/** Confronto tra due testi per righe (LCS). Pura. */
final class LineDiff
{
    /** @return list<string> */
    public static function lines(string $text): array
    {
        $text = str_replace("\r\n", "\n", $text);
        return $text === '' ? [] : explode("\n", rtrim($text, "\n"));
    }

    /**
     * @return array{lines:list<array{t:string,text:string,a:?int,b:?int}>,added:int,removed:int}|null null se il confronto e' troppo grande
     */
    public static function diff(string $old, string $new, int $maxMiddle = 1200): ?array
    {
        $A = self::lines($old);
        $B = self::lines($new);
        $n = count($A);
        $m = count($B);
        $pre = 0;
        while ($pre < $n && $pre < $m && $A[$pre] === $B[$pre]) {
            $pre++;
        }
        $suf = 0;
        while ($suf < $n - $pre && $suf < $m - $pre && $A[$n - 1 - $suf] === $B[$m - 1 - $suf]) {
            $suf++;
        }
        $am = array_slice($A, $pre, $n - $pre - $suf);
        $bm = array_slice($B, $pre, $m - $pre - $suf);
        $x = count($am);
        $y = count($bm);
        if ($x > $maxMiddle || $y > $maxMiddle) {
            return null;
        }

        $L = array_fill(0, $x + 1, array_fill(0, $y + 1, 0));
        for ($i = $x - 1; $i >= 0; $i--) {
            for ($j = $y - 1; $j >= 0; $j--) {
                $L[$i][$j] = $am[$i] === $bm[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
            }
        }

        $out = [];
        for ($k = 0; $k < $pre; $k++) {
            $out[] = ['t' => ' ', 'text' => $A[$k], 'a' => $k + 1, 'b' => $k + 1];
        }
        $i = $j = 0;
        $added = $removed = 0;
        while ($i < $x || $j < $y) {
            if ($i < $x && $j < $y && $am[$i] === $bm[$j]) {
                $out[] = ['t' => ' ', 'text' => $am[$i], 'a' => $pre + $i + 1, 'b' => $pre + $j + 1];
                $i++;
                $j++;
            } elseif ($j < $y && ($i === $x || $L[$i][$j + 1] >= $L[$i + 1][$j])) {
                $out[] = ['t' => '+', 'text' => $bm[$j], 'a' => null, 'b' => $pre + $j + 1];
                $j++;
                $added++;
            } else {
                $out[] = ['t' => '-', 'text' => $am[$i], 'a' => $pre + $i + 1, 'b' => null];
                $i++;
                $removed++;
            }
        }
        for ($k = $suf; $k > 0; $k--) {
            $out[] = ['t' => ' ', 'text' => $A[$n - $k], 'a' => $n - $k + 1, 'b' => $m - $k + 1];
        }
        return ['lines' => $out, 'added' => $added, 'removed' => $removed];
    }
}
