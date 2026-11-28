# Orchestrazione, task e worker

## Progetto
Stati: `PLANNING` → `AWAITING_APPROVAL` → `RUNNING` → `COMPLETED`; in qualsiasi momento `PAUSED` (si riprende) o `CANCELLED`.
Il progetto nasce da un nome e da una descrizione in linguaggio naturale. Non esistono tabelle separate per requisiti e decisioni di progetto: vivono nella memoria di progetto (Fase 3).

## Workflow a 12 fasi (`config/workflow.php`)
Ricezione → Analisi → Progettazione → Pianificazione → Design → Sviluppo → Revisione → Testing → Sicurezza → Correzioni → Validazione → Consegna.
1. **Ricezione**: creazione del progetto; nascono 3 task: analisi (Business Analyst) → progettazione (Architect) → pianificazione (Project Manager). Partono subito.
2. Il **Project Manager** risponde con un piano JSON (task, ruolo, fase, priorità, dipendenze). `PlanParser` lo valida: ruoli esistenti con agente attivo, dipendenze esistenti e **senza cicli (DAG)**, fasi note. Se il piano non è valido il task di pianificazione fallisce e il tentativo successivo riceve l'elenco degli errori.
3. **Nessuna fase si salta senza motivo**: design, sviluppo, revisione, testing e sicurezza devono comparire oppure essere elencate in `skipped_phases` con una motivazione (registrata come evento `PHASE_SKIPPED`).
4. Il motore aggiunge il task di **consegna/validazione** (PM) se il piano non lo prevede.
5. Il progetto passa in `AWAITING_APPROVAL`: **tu approvi il piano** prima che parta l'esecuzione.
6. Esecuzione in parallelo dove le dipendenze lo permettono.
7. **Revisione → correzioni → nuova revisione**: se il Code Reviewer risponde `ESITO: MODIFICHE RICHIESTE`, il motore crea un task di correzione per lo sviluppatore e una nuova revisione, fino a 2 cicli; poi il task di revisione si blocca e serve il tuo intervento. Se l'esito non è riconoscibile non parte alcun ciclo (e lo scrive nel registro del task).
8. Il progetto si completa quando tutti i task non annullati sono `COMPLETED`.

## Correzioni 0.6 (ciclo di revisione e recupero)
- **Bug del ciclo di revisione**: quando una revisione chiedeva modifiche, il motore creava correzione e nuova revisione e poi collegava alla nuova revisione *tutti i task che dipendevano dalla vecchia*, compresa la correzione appena creata (che dipende dalla revisione): dipendenza circolare, `DomainException`, task lasciato `RUNNING`. Ora i task in attesa si leggono **prima** di creare quelli nuovi.
- **Rete di sicurezza**: qualunque errore inatteso dopo la risposta del modello porta il task nel normale ciclo di retry/fallimento invece di lasciarlo `RUNNING`.
- **Tentativi**: il recupero dei task orfani e il claim rispettano `max_attempts`; oltre il massimo il task diventa `FAILED`.
- **Contesto**: le fasi di revisione, test, sicurezza, correzione, validazione e consegna ricevono molto più testo dei task precedenti (`context_by_phase`), limitato dalla finestra di contesto del modello quando nota.
- **Numerazione**: i task hanno un numero progressivo per progetto (`tasks.number`).

## Workspace (0.8)
Protocollo testuale tra agente e sistema (`FileOpParser`): `@@@ FILE`, `@@@ PATCH` (FIND/REPLACE esatti, una sola occorrenza), `@@@ DELETE`, `@@@ READ`, `@@@ LIST`, `@@@ SEARCH`. Un blocco non chiuso (risposta troncata) non produce mai una scrittura.
Flusso in `TaskExecutor`: risposta → (continuazione automatica se troncata) → giri di lettura (max 3) → verifica di **tutte** le operazioni (`WorkspaceManager::apply`: permessi, percorso, estensione, dimensione, sintassi PHP/JSON con `token_get_all`, segnaposto, sovrascrittura sospetta) → staging → transazione sul database (versioni, registro) → promozione su disco. Un lotto rifiutato non cambia nulla e fa fallire il tentativo con il motivo (il tentativo successivo lo riceve nel prompt). Un lock per progetto (`GET_LOCK`) serializza le scritture di agenti in parallelo.
Il risultato del task contiene il testo dell'agente senza i blocchi di codice (sostituiti da segnaposto) più l'elenco delle operazioni; i task dipendenti ricevono il **contenuto vero** dei file toccati (limiti per fase, `context_by_phase`).

## Piano del PM: tolleranza agli errori (0.9)
`PlanParser` estrae il primo oggetto JSON con una scansione bilanciata attenta alle stringhe (ignora testo e parentesi graffe prima/dopo) e, se `json_decode` fallisce, lo passa a `JsonRepair`: virgole finali, commenti, a capo e tabulazioni nelle stringhe, escape non validi, virgolette interne non escapate, virgole mancanti, `True/False/None`, virgolette tipografiche. Un JSON **troncato** non viene mai «completato» in silenzio: è un errore esplicito (con suggerimento di compattare il piano). Il messaggio d'errore riporta lunghezza, inizio e fine del JSON e viene passato al tentativo successivo. Le riparazioni applicate sono restituite (`repairs`).
Recupero manuale: `POST /api/tasks/{id}/apply-plan` rilegge l'ultimo risultato del task di pianificazione (o un testo incollato) senza chiamare il modello.

## Richieste di modifica e proposte (0.9)
`ChangeRequestService`: l'utente descrive la modifica → il PM riceve richiesta originale, stato reale e task esistenti, elenco dei file, ruoli e formato (`change_format`) → risponde con una domanda (testo) o con un JSON. Il JSON è validato come un piano (nessuna fase obbligatoria, max 20 task, dipendenze da task esistenti con `#N`) e salvato in `project_proposals` come `PENDING`. L'approvazione crea i task (`WorkflowEngine::applyChange`), riapre il progetto se `COMPLETED/CANCELLED` e segna la proposta `APPROVED`. Nessun task nasce senza approvazione.
Un progetto `COMPLETED` si riapre anche aggiungendo un task a mano o rieseguendone uno; `CANCELLED` richiede «Riapri» esplicito (o l'approvazione di una proposta).

## Task
Stati: `PENDING` (attende dipendenze), `READY`, `QUEUED` (riservato), `RUNNING`, `WAITING` (riservato: attesa di input), `BLOCKED` (serve l'utente), `REVIEW` (attende la tua approvazione, per task con `needs_approval`), `FAILED`, `CANCELLED`, `COMPLETED`.
Ogni tentativo è registrato (`task_attempts`), ogni risultato conservato (`task_results`), ogni evento rilevante in `task_logs`.
Retry: fino a 3 tentativi con attesa crescente (30 s × tentativo); poi `FAILED` e un messaggio `BLOCKER` al PM. Un agente occupato non consuma tentativi. Risposta troncata dal limite di output, budget di token superato, nessun modello attivo, agente disattivato → `BLOCKED` con il motivo.
Interventi dell'utente: riprovare, annullare, riassegnare, cambiare priorità, aggiungere task a mano, approvare/respingere con feedback.

## Contesto di un task
Richiesta originale + ultime 5 note dell'utente + sintesi del piano + descrizione del task + **risultati dei soli task da cui dipende** (2500 caratteri ciascuno, 6000 in totale; 5000/11000 per la pianificazione, con segnalazione del troncamento). Non si inviano cronologie né comunicazioni non pertinenti. Il Context Manager completo è la Fase 6.

## Comunicazioni
Messaggi persistenti (`agent_messages`) con i 12 tipi del prompt master. `visibility = user` è la conversazione con te; `internal` quella tra agenti/sistema (le due non si mescolano). Generati dal motore: assegnazioni, report di completamento, blocchi, richieste di approvazione, esiti di revisione. **Non ancora attivo**: domande e risposte che un agente decide da solo di rivolgere a un altro agente durante un task; oggi gli agenti "comunicano" tramite i risultati dei task da cui dipendono.
La chat con il PM risponde ma non modifica il piano.

## Eventi
`system_events` con cursore a id crescente; le pagine li leggono con polling ogni 3 secondi (SSE rimandato alla dashboard).

## Worker
Un'unità di lavoro = `Worker::tick()`: heartbeat → recupero orfani (ogni 30 s) → dipendenze → prossimo task (priorità, poi id; salta agenti occupati e progetti in pausa) → esecuzione.
- **In background**: "Avvia worker" lancia `php.exe` (percorso trovato da solo, oppure `PHP_CLI_PATH` in `.env`) con `start /B`; il worker si registra e l'app aspetta la conferma. Log in `storage/logs/worker-N.log`. Si ferma da solo dopo 6 ore, su richiesta, o dopo 10 errori consecutivi (si riconnette al database dopo errori di connessione).
- **Dal browser**: "Esegui dal browser" chiama `/api/engine/tick` in ciclo finché la pagina è aperta.
- **Recupero**: un worker senza segnale da 7 minuti è marcato `DEAD`; un task `RUNNING` da più di 10 minuti torna `READY` (tentativo `ABANDONED`). I tempi sono lunghi perché una chiamata al modello può durare minuti senza heartbeat.
- Più worker = più agenti in parallelo (un agente esegue un solo task alla volta). Il Rate Limiter della Fase 2 resta il limite comune a tutti.

## Limiti noti
- I task producono testo e **file** (Fase 5); l'esecuzione reale del codice e i test automatici sono la Fase 8: il QA oggi può solo leggere e analizzare i file, non eseguirli.
- I permessi `workspace.*` sono applicati; `task.*` e `agent.message` no (l'orchestrazione è fatta dal sistema).
- L'approvazione del piano è tutto-o-niente: per cambiarlo si annullano/aggiungono task a mano.
- `QUEUED` e `WAITING` esistono come stati ma nessun flusso li usa ancora.
