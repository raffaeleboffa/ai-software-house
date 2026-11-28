<?php
declare(strict_types=1);

namespace App\Workspace;

/**
 * Legge le operazioni sui file dalla risposta di un agente. Pura.
 *
 *   @@@ FILE percorso            ... contenuto completo ...        @@@ END
 *   @@@ PATCH percorso           @@@ FIND / testo esatto / @@@ REPLACE / nuovo testo  (ripetibile)   @@@ END
 *   @@@ DELETE percorso
 *   @@@ READ percorso | @@@ LIST cartella | @@@ SEARCH testo
 *
 * Un blocco non chiuso (ultimo blocco del testo, "@@@ END" mai trovato) e' ambiguo: puo' essere una risposta
 * davvero troncata dal limite di token, oppure il modello ha semplicemente dimenticato "@@@ END" pur avendo
 * finito di scrivere. Il chiamante lo sa con certezza (dal finish_reason/completion_status del provider) e lo
 * comunica con $responseComplete:
 *  - $responseComplete = false (default, risposta troncata o stato non noto): il blocco NON chiude da solo,
 *    non produce alcuna operazione (comportamento prudente: meglio perdere l'ultimo file che salvarne uno a meta').
 *  - $responseComplete = true (il provider conferma che il modello ha finito di sua iniziativa): il blocco
 *    viene chiuso implicitamente a fine testo, cosi' un intero file completo non va perso per la sola
 *    dimenticanza di "@@@ END".
 */
final class FileOpParser
{
    /**
     * @return array{ops:list<array<string,mixed>>,reads:list<array<string,string>>,errors:list<string>,incomplete:bool,stripped:string,notes:list<string>}
     */
    public static function parse(string $text, bool $responseComplete = false): array
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $ops = [];
        $reads = [];
        $errors = [];
        $incomplete = false;
        $notes = [];
        $kept = [];
        $n = count($lines);

        for ($i = 0; $i < $n; $i++) {
            $line = rtrim($lines[$i], "\r");
            if (preg_match('/^@@@ (FILE|PATCH|DELETE|READ|LIST|SEARCH)\s*(.*)$/', $line, $m) !== 1) {
                if ($line !== '@@@ END') { // un "@@@ END" fuori da un blocco e' solo rumore del modello
                    $kept[] = $line;
                }
                continue;
            }
            $kind = $m[1];
            $arg = trim($m[2]);

            if ($kind === 'DELETE') {
                $ops[] = ['op' => 'delete', 'path' => $arg];
                $kept[] = "[eliminazione richiesta: {$arg}]";
                continue;
            }
            if ($kind === 'READ' || $kind === 'LIST' || $kind === 'SEARCH') {
                $reads[] = ['op' => strtolower($kind), 'arg' => $arg];
                continue;
            }

            // Blocchi FILE / PATCH: fino a "@@@ END"
            $body = [];
            $closed = false;
            for ($i++; $i < $n; $i++) {
                $l = rtrim($lines[$i], "\r");
                if ($l === '@@@ END') {
                    $closed = true;
                    break;
                }
                $body[] = $l;
            }
            if (!$closed) {
                if ($responseComplete) {
                    // Il provider conferma che il modello ha finito di sua iniziativa: manca solo "@@@ END",
                    // non il contenuto. Si chiude il blocco con quanto raccolto, invece di scartare tutto.
                    $closed = true;
                    $notes[] = "Blocco {$kind} \"{$arg}\" senza \"@@@ END\" finale: chiuso automaticamente (la risposta risultava comunque completa).";
                } else {
                    $incomplete = true;
                    $errors[] = "Blocco {$kind} \"{$arg}\" non chiuso con \"@@@ END\": la risposta sembra interrotta, nessuna modifica applicata a questo file.";
                    $kept[] = "[blocco non chiuso: {$arg}]";
                    break;
                }
            }
            if ($kind === 'FILE') {
                $ops[] = ['op' => 'write', 'path' => $arg, 'content' => self::fileContent($arg, $body)];
                $kept[] = "[file scritto: {$arg}]";
            } else {
                $edits = self::edits($body, $err);
                if ($err !== null) {
                    $errors[] = "PATCH \"{$arg}\": {$err}";
                } else {
                    $ops[] = ['op' => 'patch', 'path' => $arg, 'edits' => $edits];
                }
                $kept[] = "[patch: {$arg}]";
            }
        }
        return ['ops' => $ops, 'reads' => $reads, 'errors' => $errors, 'incomplete' => $incomplete, 'stripped' => trim(implode("\n", $kept)), 'notes' => $notes];
    }

    /** @param list<string> $body */
    private static function fileContent(string $path, array $body): string
    {
        // Alcuni modelli racchiudono il codice in un blocco ```: lo si toglie (tranne per i file Markdown).
        if (strtolower((string) pathinfo($path, PATHINFO_EXTENSION)) !== 'md') {
            $first = 0;
            while ($first < count($body) && trim($body[$first]) === '') {
                $first++;
            }
            $last = count($body) - 1;
            while ($last >= 0 && trim($body[$last]) === '') {
                $last--;
            }
            if ($first < $last && preg_match('/^```[A-Za-z0-9_-]*$/', trim($body[$first])) === 1 && trim($body[$last]) === '```') {
                $body = array_slice($body, $first + 1, $last - $first - 1);
            }
        }
        return implode("\n", $body) . "\n";
    }

    /**
     * @param list<string> $body
     * @return list<array{find:string,replace:string}>
     */
    private static function edits(array $body, ?string &$error): array
    {
        $error = null;
        $edits = [];
        $mode = null;
        $find = $repl = [];
        $flush = static function () use (&$edits, &$find, &$repl): void {
            $edits[] = ['find' => implode("\n", $find), 'replace' => implode("\n", $repl)];
            $find = $repl = [];
        };
        foreach ($body as $l) {
            if ($l === '@@@ FIND') {
                if ($mode === 'replace') {
                    $flush();
                }
                $mode = 'find';
            } elseif ($l === '@@@ REPLACE') {
                if ($mode !== 'find') {
                    $error = '"@@@ REPLACE" senza un "@@@ FIND" precedente.';
                    return [];
                }
                $mode = 'replace';
            } elseif ($mode === 'find') {
                $find[] = $l;
            } elseif ($mode === 'replace') {
                $repl[] = $l;
            } elseif (trim($l) !== '') {
                $error = 'testo fuori da FIND/REPLACE.';
                return [];
            }
        }
        if ($mode === 'replace') {
            $flush();
        } else {
            $error = 'ogni PATCH richiede "@@@ FIND" e "@@@ REPLACE".';
            return [];
        }
        foreach ($edits as $e) {
            if (trim($e['find']) === '') {
                $error = 'il testo da cercare (FIND) non puo\' essere vuoto.';
                return [];
            }
        }
        return $edits;
    }
}
