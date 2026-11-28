# AI Software House

Piattaforma PHP 8.2+ + MySQL/MariaDB in cui agenti AI specializzati collaborano allo sviluppo software.
Stato attuale: **0.9.0 — Fase 5 (Workspace) + orchestrazione + piattaforma**. Cosa manca: **docs/ROADMAP.md**. Guida completa: **GUIDA.md**. - vedi `docs/STATUS.md`.

## Installazione su XAMPP (nessun terminale)

1. Usa un XAMPP con **PHP 8.2 o superiore** (Apache e MySQL avviati dal pannello di controllo).
2. Copia la cartella `ai-software-house` in `C:\xampp\htdocs\`.
3. Apri `http://localhost/ai-software-house/` : ti porta all'installazione guidata.
4. Conferma i dati del database (in XAMPP: host `127.0.0.1`, utente `root`, password vuota) e crea l'amministratore.
5. Fatto: accedi dalla stessa pagina.

Requisiti Apache: `mod_rewrite` attivo e `AllowOverride All` per htdocs (impostazioni predefinite di XAMPP).

## Aggiornamento da una versione precedente

Sostituisci i file (non toccare `.env`), apri la home e, se compare, premi **Applica aggiornamenti al database**.

## Primo uso del provider AI

1. Dalla home apri **Provider AI** e aggiungi la tua chiave `nvapi-…`.
2. Premi **Scarica elenco modelli**, attiva quelli da usare e inserisci contesto e output massimo.
3. Invia la **richiesta di prova**.

## Primo uso degli agenti

1. Dalla home applica l'aggiornamento al database.
2. Apri **Agenti** e premi **Aggiungi agenti predefiniti**.
3. Apri un agente, scegli un modello (o lascia «Automatico») e prova **Esegui**.
4. In **Memoria** puoi inserire standard aziendali o note per un agente: verranno inviati solo quando pertinenti.

## Primo progetto

1. Applica l'aggiornamento al database dalla home e assicurati di avere gli agenti predefiniti e almeno un modello attivo.
2. Apri **Progetti**, descrivi cosa vuoi realizzare e crea il progetto.
3. Nel pannello **Motore** premi **Avvia worker in background** (oppure spunta **Esegui dal browser**).
4. Quando il Project Manager ha prodotto il piano, controllalo e premi **Approva il piano e avvia**.
5. Segui task, comunicazioni ed eventi; apri un task per leggerne il risultato.

Prova prima con un progetto piccolo: ogni task è una richiesta reale al modello e consuma token.

## Controlli opzionali (da terminale)
- `php scripts/lint.php` - sintassi di tutti i file
- `php tests/run.php` - test unitari senza database
