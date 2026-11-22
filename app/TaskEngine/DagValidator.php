<?php
declare(strict_types=1);

namespace App\TaskEngine;

/** Controlli sul grafo delle dipendenze (DAG). Pura: nessun accesso al database. */
final class DagValidator
{
    /**
     * Nodi coinvolti in un ciclo (o che dipendono da uno). Vuoto = grafo valido.
     * Ogni arco e' [task, dipende_da].
     *
     * @param list<int|string> $nodes
     * @param list<array{0:int|string,1:int|string}> $edges
     * @return list<int|string>
     */
    public static function cyclicNodes(array $nodes, array $edges): array
    {
        $deps = [];
        $dependents = [];
        foreach ($nodes as $n) {
            $deps[$n] = 0;
            $dependents[$n] = [];
        }
        foreach ($edges as [$task, $dep]) {
            if ($task === $dep) {
                return [$task];
            }
            if (!isset($deps[$task], $deps[$dep])) {
                continue;
            }
            $deps[$task]++;
            $dependents[$dep][] = $task;
        }
        $queue = array_keys(array_filter($deps, static fn(int $c): bool => $c === 0));
        $done = 0;
        while ($queue !== []) {
            $n = array_shift($queue);
            $done++;
            foreach ($dependents[$n] as $m) {
                if (--$deps[$m] === 0) {
                    $queue[] = $m;
                }
            }
        }
        if ($done === count($nodes)) {
            return [];
        }
        return array_values(array_keys(array_filter($deps, static fn(int $c): bool => $c > 0)));
    }

    /**
     * Aggiungere "task dipende da dep" creerebbe un ciclo?
     *
     * @param list<array{0:int|string,1:int|string}> $edges archi esistenti [task, dipende_da]
     */
    public static function wouldCreateCycle(array $edges, int|string $task, int|string $dep): bool
    {
        if ($task === $dep) {
            return true;
        }
        $adj = [];
        foreach ($edges as [$t, $d]) {
            $adj[$t][] = $d;
        }
        // Se "dep" dipende (anche indirettamente) da "task", il nuovo arco chiuderebbe un ciclo.
        $stack = [$dep];
        $seen = [];
        while ($stack !== []) {
            $n = array_pop($stack);
            if ($n === $task) {
                return true;
            }
            if (isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            foreach ($adj[$n] ?? [] as $next) {
                $stack[] = $next;
            }
        }
        return false;
    }
}
