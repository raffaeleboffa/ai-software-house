<?php
declare(strict_types=1);

namespace App\TaskEngine;

/** Estrae e valida il piano JSON prodotto dal Project Manager. Pura: testabile senza database. */
final class PlanParser
{
    /** Primo oggetto JSON della risposta (scansione bilanciata, attenta alle stringhe). Se non si chiude, restituisce il resto. */
    public static function extractJson(string $text): ?string
    {
        if (preg_match('/\{\s*"(?:summary|tasks|skipped_phases)"/', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $start = (int) $m[0][1];
        } else {
            $start = strpos($text, '{');
            if ($start === false) {
                return null;
            }
        }
        $depth = 0;
        $inStr = false;
        $n = strlen($text);
        for ($i = $start; $i < $n; $i++) {
            $c = $text[$i];
            if ($inStr) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === '"') {
                    $inStr = false;
                }
                continue;
            }
            if ($c === '"') {
                $inStr = true;
            } elseif ($c === '{') {
                $depth++;
            } elseif ($c === '}' && --$depth === 0) {
                return substr($text, $start, $i - $start + 1);
            }
        }
        return substr($text, $start);
    }

    /** Candidati da provare: oggetto bilanciato, poi "dalla prima { all'ultima }". @return list<string> */
    private static function candidates(string $text): array
    {
        $first = self::extractJson($text);
        if ($first === null) {
            return [];
        }
        $out = [$first];
        $a = strpos($text, $first);
        $b = strrpos($text, '}');
        if ($a !== false && $b !== false && $b > $a) {
            $wide = substr($text, $a, $b - $a + 1);
            if ($wide !== $first) {
                $out[] = $wide;
            }
        }
        return $out;
    }

    /**
     * @param list<string> $repairs riparazioni applicate (uscita)
     * @return array<string,mixed>
     * @throws PlanException
     */
    private static function decode(string $text, array &$repairs): array
    {
        $cands = self::candidates($text);
        if ($cands === []) {
            throw new PlanException(['Nessun oggetto JSON trovato nella risposta: rispondi con il piano in formato JSON.']);
        }
        $truncated = false;
        foreach ($cands as $cand) {
            $d = json_decode($cand, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_array($d)) {
                return $d;
            }
            $r = JsonRepair::repair($cand);
            $d = json_decode($r['json'], true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_array($d) && !$r['truncated']) {
                $repairs = $r['repairs'];
                return $d;
            }
            $truncated = $truncated || $r['truncated'];
        }
        $c = $cands[0];
        $len = mb_strlen($c);
        throw new PlanException([
            'JSON non valido (' . json_last_error_msg() . ').'
            . ($truncated ? ' La risposta sembra TRONCATA (parentesi o virgolette non chiuse): il piano e\' troppo lungo, rendilo piu\' compatto (massimo 25 task, ogni descrizione sotto i 300 caratteri).' : '')
            . " Lunghezza: {$len} caratteri. Inizio: \"" . mb_substr($c, 0, 100) . '" ... Fine: "' . mb_substr($c, max(0, $len - 100)) . '".'
            . ' Errori tipici da evitare: virgolette doppie non escapate dentro le stringhe, a capo dentro le stringhe, commenti, virgole finali, testo prima o dopo il JSON.',
        ]);
    }

    /**
     * @param list<string> $roleSlugs     ruoli con almeno un agente attivo
     * @param list<string> $planPhases    fasi ammesse nel piano
     * @param list<string> $requiredPhases fasi che devono comparire o essere motivate
     * @param list<int> $existingNumbers numeri dei task gia' esistenti a cui un nuovo task puo' fare riferimento con "#N" (richieste di modifica)
     * @return array{summary:string,skipped:list<array{phase:string,reason:string}>,tasks:list<array<string,mixed>>,repairs:list<string>}
     * @throws PlanException
     */
    public static function parse(string $text, array $roleSlugs, array $planPhases, array $requiredPhases, int $maxTasks = 40, array $existingNumbers = []): array
    {
        $repairs = [];
        $data = self::decode($text, $repairs);

        $errors = [];
        $summary = is_string($data['summary'] ?? null) ? trim($data['summary']) : '';
        if ($summary === '') {
            $errors[] = '"summary" mancante.';
        }

        $skipped = [];
        foreach ((array) ($data['skipped_phases'] ?? []) as $s) {
            $phase = is_array($s) && is_string($s['phase'] ?? null) ? $s['phase'] : '';
            $reason = is_array($s) && is_string($s['reason'] ?? null) ? trim($s['reason']) : '';
            if (!in_array($phase, $planPhases, true)) {
                $errors[] = 'skipped_phases: fase sconosciuta "' . $phase . '".';
            } elseif (mb_strlen($reason) < 10) {
                $errors[] = "skipped_phases: la fase {$phase} richiede una motivazione concreta.";
            } else {
                $skipped[] = ['phase' => $phase, 'reason' => mb_substr($reason, 0, 300)];
            }
        }

        $raw = $data['tasks'] ?? null;
        if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
            throw new PlanException(array_merge($errors, ['"tasks" deve essere un elenco non vuoto.']));
        }
        if (count($raw) > $maxTasks) {
            $errors[] = 'Troppi task: massimo ' . $maxTasks . '.';
        }

        $tasks = [];
        $keys = [];
        foreach ($raw as $i => $t) {
            $n = $i + 1;
            if (!is_array($t)) {
                $errors[] = "Task #{$n}: formato non valido.";
                continue;
            }
            $key = is_string($t['key'] ?? null) ? $t['key'] : '';
            if (preg_match('/^[a-z0-9_-]{1,30}$/', $key) !== 1) {
                $errors[] = "Task #{$n}: key non valida (usa minuscole, numeri, - e _).";
                continue;
            }
            if (isset($keys[$key])) {
                $errors[] = "Task {$key}: key duplicata.";
                continue;
            }
            $keys[$key] = true;

            $title = is_string($t['title'] ?? null) ? trim($t['title']) : '';
            $desc = is_string($t['description'] ?? null) ? trim($t['description']) : '';
            $role = is_string($t['role'] ?? null) ? $t['role'] : '';
            $phase = is_string($t['phase'] ?? null) ? $t['phase'] : '';
            if (mb_strlen($title) < 3 || mb_strlen($title) > 190) {
                $errors[] = "Task {$key}: titolo da 3 a 190 caratteri.";
            }
            if (mb_strlen($desc) < 10 || mb_strlen($desc) > 4000) {
                $errors[] = "Task {$key}: descrizione da 10 a 4000 caratteri.";
            }
            if (!in_array($role, $roleSlugs, true)) {
                $errors[] = "Task {$key}: ruolo \"{$role}\" sconosciuto o senza agente attivo (validi: " . implode(', ', $roleSlugs) . ').';
            }
            if (!in_array($phase, $planPhases, true)) {
                $errors[] = "Task {$key}: fase \"{$phase}\" non ammessa (valide: " . implode(', ', $planPhases) . ').';
            }
            $prio = $t['priority'] ?? 4;
            if (!is_int($prio) || $prio < 1 || $prio > 6) {
                $prio = 4;
            }
            $deps = $t['depends_on'] ?? [];
            if (!is_array($deps)) {
                $errors[] = "Task {$key}: depends_on deve essere un elenco.";
                $deps = [];
            }
            // "#N" = task GIA' ESISTENTE del progetto (solo nelle richieste di modifica); il resto sono chiavi del piano.
            $depKeys = [];
            $depExisting = [];
            foreach ($deps as $d) {
                $d = trim((string) $d);
                if (preg_match('/^#(\d+)$/', $d, $mm) === 1) {
                    $depExisting[] = (int) $mm[1];
                } elseif ($d !== '') {
                    $depKeys[] = $d;
                }
            }
            $tasks[] = [
                'key' => $key, 'title' => $title, 'description' => $desc, 'role' => $role, 'phase' => $phase, 'priority' => $prio,
                'depends_on' => array_values(array_unique($depKeys)), 'depends_existing' => array_values(array_unique($depExisting)),
                'needs_approval' => ($t['needs_approval'] ?? false) === true,
            ];
        }

        $edges = [];
        foreach ($tasks as $t) {
            foreach ($t['depends_on'] as $d) {
                if (!isset($keys[$d])) {
                    $errors[] = "Task {$t['key']}: dipende da \"{$d}\", che non esiste.";
                } else {
                    $edges[] = [$t['key'], $d];
                }
            }
            foreach ($t['depends_existing'] as $num) {
                if (!in_array($num, $existingNumbers, true)) {
                    $errors[] = "Task {$t['key']}: dipende dal task #{$num}, che non esiste nel progetto" . ($existingNumbers === [] ? ' (in un piano iniziale si dipende solo da altri task del piano, per chiave).' : '.');
                }
            }
            if ($t['phase'] === 'review' && $t['depends_on'] === [] && $t['depends_existing'] === []) {
                $errors[] = "Task {$t['key']}: un task di revisione deve dipendere dai task che revisiona.";
            }
        }
        if ($errors === []) {
            $cyc = DagValidator::cyclicNodes(array_keys($keys), $edges);
            if ($cyc !== []) {
                $errors[] = 'Dipendenze circolari tra: ' . implode(', ', $cyc) . '.';
            }
        }

        $present = array_unique(array_column($tasks, 'phase'));
        $skippedPhases = array_column($skipped, 'phase');
        foreach ($requiredPhases as $ph) {
            if (!in_array($ph, $present, true) && !in_array($ph, $skippedPhases, true)) {
                $errors[] = "La fase \"{$ph}\" non compare nel piano e non e' in skipped_phases con una motivazione.";
            }
        }

        if ($errors !== []) {
            throw new PlanException($errors);
        }
        return ['summary' => mb_substr($summary, 0, 2000), 'skipped' => $skipped, 'tasks' => $tasks, 'repairs' => $repairs];
    }
}
