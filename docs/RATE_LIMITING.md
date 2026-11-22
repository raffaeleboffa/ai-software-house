# Rate limiting e coda richieste AI

## Principio
Nessun agente chiama le API: ogni richiesta e' una riga di `ai_requests` e passa da `AiProviderManager`.
Il limite e' **in RPM** (richieste nella finestra), non sulle richieste simultanee; la concorrenza e' un secondo limite configurabile (default 2).

## Valori iniziali (modificabili da /providers)
limite 30 RPM, buffer 3 (soglia operativa 27), finestra 60 s, concorrenza 2, retry max 4, ritardo 5 s -> max 60 s, timeout 120 s.
Non sono quote garantite: dipendono da account, chiave e modello.

## Algoritmo (`app/RateLimiter/RateLimiter.php`)
Una transazione per decisione, con `SELECT ... FOR UPDATE` sulla riga della credenziale (serializza i processi concorrenti). Tempo = `NOW(3)` del database.
1. Cooldown attivo (dopo un 429 / Retry-After)? -> attesa fino a `blocked_until`.
2. Richieste in corso >= concorrenza? -> riprova tra 750 ms. Le lease scadute (worker morto) vengono liberate.
3. Slot nella finestra >= soglia? -> attesa = scadenza dello slot che deve uscire dalla finestra.
4. Limite per modello (se impostato) con la stessa logica.
5. Altrimenti inserisce lo slot (`rate_limit_slots`) e concede.

Slot, concorrenza e cooldown sono **per API key**: con piu' chiavi i limiti sono indipendenti.

## Coda (`RequestQueue`)
Priorita': 1 Project Manager, 2 bloccanti, 3 correzioni critiche, 4 sviluppo, 5 analisi/revisione, 6 secondarie.
Ordine: priorita' effettiva (guadagna 1 livello ogni 10 minuti in coda, per evitare starvation), poi ordine di arrivo.
Le continuazioni (Fase 6) sono richieste normali: stessa coda, stesso limiter.

## Errori e retry (`ErrorClassifier`, `Backoff`)
| Esito | Categoria | Retry |
|---|---|---|
| 429 | RATE_LIMIT | si, rispetta Retry-After, mette la chiave in pausa |
| 500/502/503, 408/504, timeout, connessione interrotta | API_ERROR / TIMEOUT | si |
| risposta vuota o malformata | AI_OUTPUT_ERROR | si |
| 400 (token), 401/403, 404, SSL | API_ERROR | no |

Backoff esponenziale con jitter: meta' fissa + meta' casuale, mai sotto Retry-After.
Esauriti i tentativi: stato FAILED e log `system_logs`. La notifica al Project Manager arriva con la Fase 4.
`finish_reason = length` NON e' un errore: la richiesta e' COMPLETED con `completion_status = OUTPUT_LIMIT_REACHED`; la ripresa e' la Fase 6.

## Cosa non e' ancora coperto
- Nessun worker in background: oggi le richieste vengono eseguite in modo sincrono (prova di connessione) o con `runNext()`. I worker arrivano in Fase 4.
- Lo streaming e' implementato nel client ma non e' ancora usato; salvataggio progressivo e chunk sono Fase 5-6.
