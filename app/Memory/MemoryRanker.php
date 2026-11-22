<?php
declare(strict_types=1);

namespace App\Memory;

/**
 * Selezione deterministica delle memorie pertinenti. Pura (niente DB, niente rete): testabile.
 * Il modello non deve "ricordare": il sistema recupera solo cio' che serve per il task corrente.
 */
final class MemoryRanker
{
    private const STOP = [
        'che', 'chi', 'con', 'per', 'tra', 'fra', 'come', 'dove', 'quando', 'cosa', 'sono', 'sia', 'del', 'della', 'delle', 'dei', 'degli', 'dello',
        'nel', 'nella', 'nelle', 'nei', 'negli', 'sul', 'sulla', 'sulle', 'sui', 'alla', 'alle', 'agli', 'una', 'uno', 'gli', 'le', 'lo', 'il', 'la',
        'questo', 'questa', 'questi', 'queste', 'quello', 'quella', 'anche', 'ogni', 'piu', 'più', 'non', 'devi', 'deve', 'fare', 'fai', 'puoi',
        'the', 'and', 'for', 'with', 'that', 'this', 'from', 'are', 'was', 'you', 'your', 'have', 'has', 'not', 'but', 'all', 'can',
    ];

    /** @return list<string> */
    public static function keywords(string $text, int $max = 12): array
    {
        preg_match_all('/[\p{L}\p{N}_]{3,}/u', mb_strtolower($text), $m);
        $out = [];
        foreach ($m[0] as $w) {
            if (!in_array($w, self::STOP, true) && !isset($out[$w])) {
                $out[$w] = true;
            }
        }
        return array_slice(array_keys($out), 0, $max);
    }

    /**
     * @param array<string,mixed> $e
     * @param list<string> $keywords
     * @return array{score:float,hits:int}
     */
    public static function score(array $e, array $keywords, int $now, ?int $agentId, ?int $projectId): array
    {
        $title = (string) $e['title'];
        $tags = (string) ($e['tags'] ?? '');
        $content = (string) $e['content'];
        $hits = 0;
        foreach ($keywords as $k) {
            $hits += (mb_stripos($title, $k) !== false ? 3 : 0) + (mb_stripos($tags, $k) !== false ? 2 : 0) + (mb_stripos($content, $k) !== false ? 1 : 0);
        }
        $relevance = $keywords === [] ? 0.0 : $hits / (count($keywords) * 6);

        $importance = (int) $e['importance'];
        $ts = strtotime((string) $e['updated_at'] . ' UTC') ?: $now;
        $days = max(0.0, ($now - $ts) / 86400);
        $score = $relevance
            + ($importance / 5) * 0.4
            + exp(-$days / 90) * 0.2
            + ($importance >= 5 ? 0.5 : 0.0)
            + (($e['scope'] === 'agent' && $agentId !== null && (int) $e['scope_id'] === $agentId) ? 0.15 : 0.0)
            + (($e['scope'] === 'project' && $projectId !== null && (int) $e['scope_id'] === $projectId) ? 0.25 : 0.0);
        return ['score' => $score, 'hits' => $hits];
    }

    /**
     * Ordina le candidate. Entrano solo quelle con almeno una corrispondenza testuale
     * oppure essenziali (importanza 5).
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>> ciascuna con 'score' e 'hits'
     */
    public static function rank(array $entries, string $query, int $now, ?int $agentId = null, ?int $projectId = null): array
    {
        $kw = self::keywords($query);
        $out = [];
        foreach ($entries as $e) {
            $s = self::score($e, $kw, $now, $agentId, $projectId);
            if ($s['hits'] > 0 || (int) $e['importance'] >= 5) {
                $out[] = $e + ['score' => round($s['score'], 4), 'hits' => $s['hits']];
            }
        }
        usort($out, static fn(array $a, array $b): int => $b['score'] <=> $a['score'] ?: ((int) $b['id'] <=> (int) $a['id']));
        return $out;
    }

    /**
     * Applica i limiti: numero massimo di voci e budget di caratteri complessivo.
     *
     * @param list<array<string,mixed>> $ranked
     * @return list<array<string,mixed>> con 'excerpt'
     */
    public static function select(array $ranked, int $topK, int $charBudget, int $perEntryMax = 600): array
    {
        $picked = [];
        $used = 0;
        foreach ($ranked as $e) {
            if (count($picked) >= $topK) {
                break;
            }
            $content = trim((string) $e['content']);
            $excerpt = mb_strlen($content) > $perEntryMax ? mb_substr($content, 0, $perEntryMax - 1) . '…' : $content;
            $cost = mb_strlen((string) $e['title']) + mb_strlen($excerpt) + 24;
            if ($used + $cost > $charBudget) {
                continue;
            }
            $used += $cost;
            $picked[] = $e + ['excerpt' => $excerpt];
        }
        return $picked;
    }
}
