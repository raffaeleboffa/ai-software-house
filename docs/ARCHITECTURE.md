# Architettura

## Ambiguita' individuate e decisioni
| # | Tema | Decisione / assunzione |
|---|------|------------------------|
| 1 | Concorrenza NVIDIA | Il limite documentato dagli utenti e' in RPM (~40 sull'account gratuito), non sulle richieste simultanee. Rate Limiter condiviso in RPM + concorrenza configurabile (iniziale 2). Da misurare sul tuo account. |
| 2 | Modelli per agente | Gli ID dei modelli NIM non vanno cablati nel codice: tabella `provider_models` popolata da Settings, verificata a runtime. |
| 3 | Sandbox | **Decisione: niente Docker** (solo XAMPP). Il codice generato si verifica con `php -l`, test PHP CLI con timeout in una cartella dedicata e analisi statica. Questo NON e' un isolamento reale: il codice generato va trattato come non fidato e rivisto prima dell'uso. Limite dichiarato. |
| 4 | Worker | **Decisione: niente servizi esterni.** Il worker (PHP CLI) viene avviato dall'app stessa con `php.exe` di XAMPP in background (heartbeat + recupero). Se Windows/antivirus blocca l'avvio, fallback: la dashboard fa da motore (polling che esegue un passo alla volta). Da validare in Fase 4. |
| 5 | SSE con PHP | Un worker FPM/Apache per connessione: SSE a vita breve (30-60 s) con `Last-Event-ID`, `session_write_close()` prima dello stream; fallback polling. |
| 6 | Editor | **Decisione: niente Monaco e nessuna dipendenza esterna.** La pagina Workspace (Fase 5) usa solo HTML/CSS/JS propri: albero dei file, visualizzatore con numeri di riga e area di testo per le modifiche. Nessun file scaricato a mano. |
| 7 | Streaming NVIDIA | Fatto solo nei worker CLI (cURL con write callback), mai in richieste HTTP della dashboard. |
| 8 | Rilevamento troncatura | Si assume un'API compatibile OpenAI con `finish_reason` (`length` = limite output). Da verificare con una chiamata reale in Fase 2. |
| 9 | Stack dei progetti generati | Lo stack vietato vale per la piattaforma. Per i prodotti generati si assume lo stesso stack salvo richiesta diversa. |
| 14 | Versionamento | **Decisione: niente Git.** Versioni dei file, cronologia e confronto (diff per righe) sono implementati internamente in PHP con tabelle `file_versions` e `file_operations`. |
| 12 | Database | XAMPP include **MariaDB**, non MySQL 8. Le migrazioni usano solo SQL compatibile con entrambi (nessun `utf8mb4_0900`, niente funzioni solo-MySQL). `SKIP LOCKED` richiede MariaDB >= 10.6. |
| 13 | Installazione | Installer web (`/setup`): solo da localhost e solo finche' non esiste un utente. Root `.htaccess` blocca `.env`, `app/`, `storage/`, `workspace/`... |
| 10 | Multiutente | Utenti con ruoli admin/operator/viewer; progetti collegati a un proprietario. |
| 11 | Cifratura API key | Cifratura a riposo (OpenSSL AES-256-GCM) con chiave in `.env`, introdotta in Fase 2. |

## Moduli (app/)
- **Core**: Env, Config, Database, Logger, ErrorHandler, Router, Request/Response, Session, Csrf, Migrator. (Fase 1, implementato)
- **Providers / RateLimiter**: unico punto di uscita verso le API AI; coda con priorita' su MySQL, slot con `SELECT ... FOR UPDATE`, retry con backoff+jitter, `Retry-After`. (Fase 2)
- **Agents / Memory**: istanze operative, prompt, permessi, memoria a 3 livelli con recupero selettivo. (Fase 3)
- **TaskEngine / Orchestrator / Workers / Communication**: task persistenti, DAG con rilevamento cicli, claim con lock, heartbeat, messaggi persistenti. (Fase 4)
- **Workspace**: file reali, staging, checkpoint, chunk, patch strutturate, Git. (Fase 5)
- **Context Manager + Recovery**: budget token, prompt di continuazione da checkpoint, assemblaggio atomico. (Fase 6)
- **QA / Security**: lint, PHPUnit in sandbox, code review, controlli sicurezza. (Fase 8)

## Flusso di una richiesta AI (progetto)
Agente -> Context Manager (prompt minimo + stima token) -> Provider Manager -> coda `ai_requests` -> Rate Limiter (slot) -> NVIDIA -> verifica completezza (`COMPLETED`, `OUTPUT_LIMIT_REACHED`, ...) -> chunk/checkpoint -> assemblaggio -> validazione -> promozione da staging.
Ogni continuazione e' una nuova richiesta e passa dallo stesso Rate Limiter.

## Principi di Fase 1
Nessun segreto nel repository; query solo parametrizzate; errori centralizzati con riferimento (`ref`) mostrato all'utente e stack trace solo nei log; date in UTC.
