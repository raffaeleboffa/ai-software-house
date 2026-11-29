<?php
declare(strict_types=1);

namespace App\Workspace;

/** Lato "agente" del workspace: protocollo, contesto, letture e scritture con i permessi dell'agente. */
final class AgentWorkspace
{
    public function __construct(private readonly WorkspaceManager $ws = new WorkspaceManager())
    {
    }

    /** @param list<string> $perms */
    public static function hasAccess(array $perms): bool
    {
        return (bool) array_intersect($perms, ['workspace.read', 'workspace.search', 'workspace.write', 'workspace.delete']);
    }

    /** @param list<string> $perms */
    public static function protocolText(array $perms): string
    {
        $can = static fn(string $p): bool => in_array($p, $perms, true);
        $t = "## Workspace del progetto (file reali)\nLavori sui file del progetto con comandi scritti all'inizio di una riga (la riga deve iniziare esattamente con `@@@ `):\n";
        if ($can('workspace.write')) {
            $t .= "\nModificare un file ESISTENTE (metodo PREFERITO: usalo sempre che il cambiamento non riguardi quasi tutto il file, perche' e' piu' veloce, consuma meno token e sbaglia meno):\n@@@ PATCH percorso/relativo.php\n@@@ FIND\ntesto esatto da sostituire (deve comparire UNA sola volta nel file)\n@@@ REPLACE\nnuovo testo\n@@@ END\n(in un unico blocco PATCH puoi mettere piu' coppie FIND/REPLACE, una dopo l'altra, per modificare piu' punti dello stesso file in una volta sola)\n"
                . "\nCreare un file NUOVO, oppure riscriverne uno quasi per intero (contenuto COMPLETO; usalo SOLO quando la PATCH non basta):\n@@@ FILE percorso/relativo.php\n...contenuto completo del file...\n@@@ END\n";
        }
        if ($can('workspace.delete')) {
            $t .= "\nEliminare un file: `@@@ DELETE percorso` (azione distruttiva: usala solo se serve davvero).\n";
        }
        if ($can('workspace.read')) {
            $t .= "\nLeggere il CONTENUTO di un file: `@@@ READ percorso`. Elencare una sottocartella specifica: `@@@ LIST cartella`. "
                . "L'elenco COMPLETO dei file del progetto e' GIA' riportato piu' sotto in \"File attualmente nel workspace\": NON richiederlo di nuovo con `@@@ LIST .` o `@@@ LIST` sulla radice, e' gia' li'. ";
        }
        if ($can('workspace.search')) {
            $t .= "Cercare: `@@@ SEARCH testo`. ";
        }
        if ($can('workspace.read') || $can('workspace.search')) {
            $t .= "Il risultato ti viene restituito e puoi proseguire. Chiedi le letture da sole, SENZA scrivere file nella stessa risposta. Non richiedere mai due volte la stessa lettura: se non ti basta, passa a scrivere con le informazioni che hai.\n";
        }
        $t .= "\nRegole:\n- Percorsi relativi alla radice del progetto, senza `/` iniziale e senza `..`; solo lettere, numeri, `.`, `-`, `_`; estensioni consentite: " . implode(', ', PathGuard::EXTENSIONS) . ".\n"
            . "- Mai file nascosti (come .htaccess). Massimo 500 KB per file.\n"
            . "- Contenuto sempre COMPLETO: niente segnaposto tipo \"// ... resto del codice\" (il file verrebbe rifiutato).\n"
            . "- I file PHP e JSON vengono controllati prima di essere salvati: un errore di sintassi fa rifiutare TUTTE le tue modifiche e dovrai rifarle.\n"
            . "- Una PATCH con testo ambiguo o non trovato viene rifiutata: includi abbastanza righe di contesto.\n"
            . "- Scrivi solo i file necessari al tuo task. Fuori dai blocchi puoi aggiungere una breve spiegazione: il codice NON va ripetuto nel testo.\n"
            . "- Se la tua risposta rischia di essere lunga, chiudi SEMPRE ogni blocco file con \"@@@ END\" non appena hai finito quel singolo file: cosi', anche se la risposta viene interrotta dal limite di output, i file gia' chiusi vengono salvati comunque e non li devi riscrivere.\n";
        return $t;
    }

    /**
     * Elenco dei file e, se richiesto, il contenuto dei file toccati dai task collegati.
     *
     * @param list<int> $relatedTaskIds
     */
    public function contextSection(int $projectId, array $relatedTaskIds, bool $includeFiles, int $budgetChars): string
    {
        $out = "### File attualmente nel workspace\n" . $this->ws->treeText($projectId);
        if (!$includeFiles || $relatedTaskIds === []) {
            return $out;
        }
        $files = $this->ws->currentFilesOfTasks($projectId, $relatedTaskIds);
        if ($files === []) {
            return $out;
        }
        $out .= "\n\n### Contenuto dei file prodotti dai task collegati (versione attuale)\n";
        $used = 0;
        $skipped = [];
        foreach ($files as $f) {
            $c = (string) $f['content'];
            if ($used + strlen($c) > $budgetChars) {
                $room = $budgetChars - $used;
                if ($room > 1500) {
                    $out .= "\n#### {$f['path']} (v{$f['version_no']}, TRONCATO: mostrati {$room} caratteri su " . strlen($c) . ")\n```\n" . mb_substr($c, 0, $room) . "\n```\n";
                    $used = $budgetChars;
                }
                $skipped[] = $f['path'];
                continue;
            }
            $out .= "\n#### {$f['path']} (v{$f['version_no']})\n```\n{$c}\n```\n";
            $used += strlen($c);
        }
        if ($skipped !== []) {
            $out .= "\n[Non inclusi o troncati per limiti di contesto: " . implode(', ', $skipped) . ". Usa `@@@ READ percorso` per leggerli.]\n";
        }
        return $out;
    }

    /**
     * Esegue le richieste di lettura dell'agente. Rispetta i permessi.
     *
     * @param list<array<string,string>> $reads
     * @param list<string> $perms
     */
    public function executeReads(int $projectId, array $reads, array $perms, int $budgetChars): string
    {
        $out = [];
        $used = 0;
        foreach ($reads as $r) {
            $arg = (string) $r['arg'];
            if ($r['op'] === 'read') {
                if (!in_array('workspace.read', $perms, true)) {
                    $out[] = "### READ {$arg}\n(rifiutato: manca il permesso workspace.read)";
                    continue;
                }
                $c = $this->ws->readPath($projectId, $arg);
                if ($c === null) {
                    $out[] = "### READ {$arg}\n(il file non esiste o il percorso non e' valido)";
                    continue;
                }
                $room = max(0, $budgetChars - $used);
                $shown = mb_substr($c, 0, $room);
                $out[] = "### READ {$arg}\n```\n{$shown}\n```" . (mb_strlen($c) > $room ? "\n[TRONCATO: mostrati {$room} caratteri su " . mb_strlen($c) . ']' : '');
                $used += strlen($shown);
            } elseif ($r['op'] === 'list') {
                if (!in_array('workspace.read', $perms, true)) {
                    $out[] = "### LIST {$arg}\n(rifiutato: manca il permesso workspace.read)";
                    continue;
                }
                $prefix = trim(str_replace('\\', '/', $arg), '/');
                $prefix = ($prefix === '.' || $prefix === '') ? '' : $prefix . '/';
                $lines = [];
                foreach ($this->ws->tree($projectId) as $f) {
                    if ($prefix === '' || str_starts_with((string) $f['path'], $prefix)) {
                        $lines[] = $f['path'] . ' (' . $f['size_bytes'] . ' byte)';
                    }
                }
                $out[] = "### LIST {$arg}\n" . ($lines === [] ? '(nessun file)' : implode("\n", array_slice($lines, 0, 200)));
            } else {
                if (!in_array('workspace.search', $perms, true)) {
                    $out[] = "### SEARCH {$arg}\n(rifiutato: manca il permesso workspace.search)";
                    continue;
                }
                $lines = [];
                foreach ($this->ws->search($projectId, $arg, 30) as $hit) {
                    foreach ($hit['matches'] ?: [['line' => 0, 'text' => '(nel nome del file)']] as $m) {
                        $lines[] = "{$hit['path']}:{$m['line']}: {$m['text']}";
                    }
                }
                $out[] = "### SEARCH {$arg}\n" . ($lines === [] ? '(nessun risultato)' : implode("\n", array_slice($lines, 0, 80)));
            }
        }
        return implode("\n\n", $out);
    }

    /**
     * @param array<string,mixed> $task
     * @param array<string,mixed> $agent  riga "full" dell'agente (con permissions)
     * @param list<array<string,mixed>> $ops
     * @return array{applied:list<array<string,mixed>>,rejected:list<array{path:string,op:string,reason:string}>}
     */
    public function apply(array $task, array $agent, array $ops): array
    {
        return $this->ws->apply((int) $task['project_id'], $ops, [
            'type' => 'agent', 'agent_id' => (int) $agent['id'], 'task_id' => (int) $task['id'],
            'permissions' => $agent['permissions'], 'message' => 'Task #' . $task['number'] . ': ' . mb_substr((string) $task['title'], 0, 120),
        ]);
    }
}