# Changelog

## 0.9.3 - Stile, Guida e file non più persi per i limiti di output
- Pagina Progetto riorganizzata: la chat con il Project Manager è ora subito sotto lo stato del progetto (non più in fondo dopo decine di task), con una barra di scorciatoie rapide sticky in alto (Chat, Proposte, Task, Comunicazioni, Attività).
- Elenco task: nascosti di default completati/annullati (con contatore e pulsante per mostrarli), per trovare prima ciò che serve attenzione.
- Nuova pagina **Guida**: tabella degli errori più comuni con la soluzione, cosa manca ancora nelle fasi successive, consigli per progetti più efficienti e di qualità.
- Riquadri di spiegazione in linguaggio semplice ("Cos'è questo campo?") in Provider AI, Impostazioni e nel pannello Motore, per chi configura l'app senza conoscenze tecniche.
- **Correzione**: se la risposta di un task resta troncata dal limite di output anche dopo le continuazioni automatiche, i file che l'agente aveva già scritto e chiuso correttamente prima dell'interruzione vengono ora salvati comunque nel workspace (prima andavano persi); il tentativo successivo viene avvisato di quali file sono già stati creati, così non li riscrive da capo.
- Protocollo file per gli agenti: la modifica puntuale (`@@@ PATCH`, FIND/REPLACE) è ora indicata come metodo preferito rispetto alla riscrittura completa del file, con la possibilità di più coppie FIND/REPLACE in un solo blocco.

## 0.9.2 - Niente più cicli a vuoto sulle letture del workspace
- Il protocollo dice all'agente che l'elenco dei file è già nel contesto, per non farglielo richiedere inutilmente.
- Se l'agente chiede due volte di fila la stessa lettura (`@@@ LIST`/`@@@ READ`/`@@@ SEARCH`), il sistema lo riconosce e lo forza a scrivere il risultato al giro successivo invece di concedere altri giri di lettura a vuoto; lo stesso avviso forzato si applica anche all'ultimo giro disponibile in generale.

## 0.9.1 - File completi non più scartati per un "@@@ END" dimenticato
- `FileOpParser` ora riceve il completion_status reale della risposta: un blocco `@@@ FILE`/`@@@ PATCH` senza `@@@ END` finale viene chiuso automaticamente quando il modello ha terminato di sua iniziativa (non per il limite di token), invece di scartare tutto il file. Se la risposta è davvero troncata dal limite di token, il comportamento prudente di prima resta invariato.

## 0.9.0 - Dopo la consegna, richieste al PM, piano tollerante
- Progetti conclusi riapribili; «Riesegui» e «Aggiungi task» funzionano anche a progetto completato (lo riaprono).
- Richieste di modifica al PM con proposte di task da approvare/scartare (migrazione 009), avvisi e Panoramica.
- Parser del piano tollerante (JsonRepair), troncamento segnalato, errore dettagliato; «Rielabora il risultato salvato» e piano manuale.
- docs/ROADMAP.md: cosa manca per un sistema robusto.

## 0.8.1 - Correzioni da un caso reale
- Pagina Workspace spostata su `/files` (il percorso `/workspace` era bloccato dal .htaccess).
- Revisioni: rilievi bloccanti definiti con precisione, esito basato sulla gravità, solo i bloccanti ai programmatori, rilievi precedenti alla nuova revisione, 3 cicli; azioni «Approva comunque» e «Avvia un altro ciclo».
- Task di sviluppo/correzione devono scrivere file; risposte vuote al limite di token bloccano con spiegazione; parser e continuazioni più robusti.
- Nuovo «Riesegui» per task completati.

## 0.8.0 - Workspace, esportazioni, correzioni
- Fase 5: workspace per progetto con file reali, versioni, cronologia, confronto, ripristino, ricerca, editor semplice, ZIP; protocollo `@@@` per agenti (lettura/scrittura/patch/eliminazione) con permessi, staging, validazione e registro (migrazione 008).
- Esportazioni CSV/JSON/Markdown di eventi, comunicazioni, log, richieste AI, agenti, memoria, progetto e task.
- Corretto il rifiuto «da 1 a 20000 caratteri» sui task di revisione; chat col PM con lo stato reale del progetto.

## 0.7.0 - Worker autonomi, pulizia, continuazioni
- Riavvio automatico dei worker (Supervisor, watchdog facoltativo `scripts/windows/installa-watchdog.bat`); battito di vita durante le attese; soglie di rilevamento più brevi.
- Rimozione dei worker dall'elenco; tabella motore con numero del task di progetto e nome del progetto.
- Eliminazione dei progetti (admin).
- Continuazione automatica delle risposte troncate dei task; output predefinito più alto per revisori/QA/sicurezza/PM (migrazione 007).
- Decisione di progetto: nessuna dipendenza esterna (niente Monaco/Git) per la Fase 5.

## 0.6.0 - Avvisi, correzione revisioni, numerazione
- Avvisi per piani/risultati da approvare e task falliti/bloccati: suono e notifica nel browser, beep sul PC a pagina chiusa, promemoria, impostazioni (migrazione 006: tabella notifications).
- Corretto il ciclo di revisione (dipendenza circolare) e il recupero dei task orfani senza limite di tentativi; rete di sicurezza nell'esecutore; contesto per fase più ampio per revisioni e test.
- Task numerati per progetto (tasks.number), con ricalcolo dei dati esistenti; i task in loop diventano «Fallito» e si possono riprovare.
- Versione mostrata nell'interfaccia aggiornata.

## 0.5.0 - Piattaforma, timeout, guida
- Piattaforma con barra laterale: Panoramica, Attività, Impostazioni (ambiente, log, cambio password); banner aggiornamenti e stato del motore.
- Installer: stato «database non raggiungibile» distinto da «da installare»; ricollegamento a un database esistente con APP_KEY opzionale.
- Streaming delle risposte AI con timeout di inattività, tetto di durata, lease dei task rinnovato, un solo retry sui timeout (migrazione 005).
- GUIDA.md: guida completa a ogni funzionalità.

## 0.4.0 - Fase 4 (Orchestrazione)
- Migrazione 004: progetti, task, dipendenze, tentativi, risultati, comunicazioni, eventi, worker.
- Workflow a 12 fasi con piano del PM validato (DAG, fasi motivate), approvazione utente, ciclo di revisione.
- Worker PHP CLI avviabili dall'app + motore nel browser; heartbeat e recupero dei task orfani.
- Pagine Progetti e Progetto: task, comunicazioni, chat con il PM, eventi in tempo reale (polling).

## 0.3.0 - Fase 3 (Agenti e memoria)
- Migrazione 003: ruoli, agenti, configurazioni, permessi, storico, memoria a tre livelli.
- 13 agenti predefiniti con prompt e permessi (config/agents.php), creazione e modifica dalla pagina Agenti.
- AgentRunner: esecuzione reale tramite coda e Rate Limiter, anteprima del prompt, budget token per task.
- Memoria con recupero selettivo deterministico (MemoryRanker) e pagina Memoria.

## 0.2.0 - Fase 2 (Provider AI)
- Migrazione 002, client OpenAI-compatibile per NVIDIA, Provider Manager, Rate Limiter su MySQL/MariaDB, coda con priorità e aging.
- Classificazione errori, retry con backoff+jitter, cooldown su 429/Retry-After.
- API key cifrate (OpenSSL AES-256-GCM), pagina /providers (chiavi, limiti, modelli, monitor, prova reale).
- Aggiornamento database dal browser (admin).

## 0.1.2
- Requisito PHP abbassato a 8.2 (rimosso json_validate, unica API 8.3 usata).

## 0.1.1 - XAMPP
- Installer web (/setup): crea database, .env, tabelle e primo admin; solo da localhost.
- Pagine di installazione e accesso; stato del sistema dopo il login.
- .htaccess radice: tutto passa da public/, cartelle interne vietate.
- Base path automatico per installazione in sottocartella di htdocs.
- Compatibilita' MariaDB documentata.

## 0.1.0 - Fase 1 (Fondamenta)
- Bootstrap, autoloader PSR-4, Env/Config, PDO, Logger (DB + fallback file), ErrorHandler.
- Router con middleware (auth, csrf, role), Request/Response.
- Sessioni sicure, CSRF, login con throttling, password_hash.
- Migrazioni SQL versionate con checksum e lock; migrazione 001.
- Script: migrate, create-admin, lint. Test unitari minimi.
