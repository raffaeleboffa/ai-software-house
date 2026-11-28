# AI Software House — Guida completa

Questa guida descrive **ogni funzionalità presente oggi** e indica con chiarezza ciò che non c'è ancora. Versione del progetto: 0.9.2 (Fasi 1–5: orchestrazione, piattaforma, avvisi, worker autonomi, workspace con file reali, esportazioni).

> **Stato di verifica.** Il codice è stato scritto senza poterlo eseguire nell'ambiente di sviluppo. Le Fasi 1 e 2 sono state provate dall'utente su XAMPP; le parti più recenti (agenti, orchestrazione, piattaforma) sono da collaudare. Se qualcosa non funziona, vedi «Risoluzione dei problemi» e il registro in **Impostazioni → Log di sistema**.

---

## 1. Cos'è

Una piattaforma locale in cui **agenti AI specializzati** (analista, architetto, sviluppatori, QA, revisore, ecc.) collaborano su un progetto che descrivi in linguaggio naturale: analizzano, progettano, pianificano, eseguono i task con le dipendenze, si passano i risultati, fanno revisioni e ti consegnano un resoconto. Ogni passo è una **richiesta reale** a un modello AI (oggi NVIDIA NIM) e quindi **consuma token**.

Stack: PHP 8.2, MySQL/MariaDB (PDO), HTML/CSS/JavaScript senza framework. Gira in locale su XAMPP.

**Cosa produce oggi:** testo (analisi, architettura, piani, revisioni, report) nei risultati dei task e **file reali** nel workspace di ogni progetto (§10). Il codice generato **non viene mai eseguito** (i test automatici sono la Fase 8).

---

## 2. Installazione e aggiornamenti

### 2.1 Prima installazione
1. XAMPP con **PHP 8.2 o superiore**; avvia **Apache** e **MySQL** dal pannello.
2. Copia la cartella `ai-software-house` in `C:\xampp\htdocs\`.
3. Apri `http://localhost/ai-software-house/` → ti porta a **/setup**.
4. Il controllo dell'ambiente deve essere tutto «Ok» (PHP, pdo_mysql, mbstring, json, curl, openssl, cartelle scrivibili).
5. Scegli **Nuova installazione**, conferma i dati del database (XAMPP: host `127.0.0.1`, utente `root`, password vuota, nome a scelta) e crea l'amministratore (password di almeno 12 caratteri).
6. Finito: vieni portato al login.

L'installazione si può fare **solo da localhost** e **solo finché non esiste un utente**. Crea il database se manca, scrive il file `.env`, applica le migrazioni e crea l'amministratore.

### 2.2 Aggiornare a una nuova versione (senza perdere nulla)
- **Sovrascrivi i file** nella cartella esistente. **Non eliminare la cartella** e non toccare `.env`: contiene la password del database e la chiave che decifra le tue API key.
- Apri l'app: se ci sono aggiornamenti del database compare un banner giallo in alto con **«Applica aggiornamenti»** (solo admin).
- I tuoi dati (progetti, agenti, memoria, chiavi) stanno nel database: un aggiornamento non li cancella.

### 2.3 Se l'app ti chiede di nuovo di creare un profilo
Succede quando il file `.env` è andato perso (cartella sostituita) o il database non risponde.
- **Database non raggiungibile**: se l'app era già installata e MySQL è spento (o la password in `.env` è errata) vedi la pagina *«Database non raggiungibile»*, non l'installazione. Avvia MySQL dal pannello XAMPP e ricarica.
- **`.env` perso ma database intatto**: in **/setup** scegli **«Ho già un database installato: ricollegalo e accedi»**, inserisci i dati del database e (facoltativo) la riga `APP_KEY` del vecchio `.env`. **Non viene creato nessun utente**: accedi con il tuo account di sempre.
- Senza la vecchia `APP_KEY` le API key salvate non si possono decifrare: accedi e reinseriscile in Provider AI.

### 2.4 Backup consigliato
Copia periodicamente: il **database** (phpMyAdmin → Esporta), il file **`.env`** e la cartella **`storage/`**.

---

## 3. Accesso, account e ruoli

- **Login** alla radice del sito. Se hai già una sessione valida vai direttamente alla Panoramica.
- **Blocco anti-tentativi**: dopo 5 password errate (stessa combinazione IP/utente) l'accesso è sospeso per 15 minuti.
- **Sessione**: scade dopo 2 ore di inattività (12 ore in assoluto).
- **Cambio password**: Impostazioni → Password.
- **Ruoli**: `admin` (tutto), `operator` (progetti, esecuzione agenti, memoria di agente/progetto, monitor), `viewer` (può accedere ma quasi nessuna funzione). L'installazione crea un solo **admin**. Non c'è ancora una schermata per creare altri utenti.

---

## 4. La piattaforma (layout)

- **Barra laterale**: Panoramica, Progetti, Agenti, Memoria, Attività, Provider AI, Impostazioni. *Workspace* è mostrato come «Fase 5»: non esiste ancora.
- **Barra in alto**: stato del **Motore** (quanti worker sono attivi; arancione = nessuno), pulsante **Avvisi** con il numero di avvisi da leggere (§14), utente e **Esci**.
- **Banner giallo**: compare quando ci sono aggiornamenti del database da applicare.
- Tema chiaro/scuro automatico (segue il sistema). Navigabile da tastiera; il «Vai al contenuto» è il primo elemento raggiungibile con Tab.

---

## 5. Panoramica

Una pagina che si aggiorna ogni 5 secondi con dati reali:
- **Richiede la tua attenzione**: piani da approvare, task da approvare (`REVIEW`), bloccati o falliti, task pronti senza worker.
- **Per cominciare**: lista di 5 passi (chiave API, modello, agenti, primo progetto, worker); sparisce quando è tutto fatto.
- **Indicatori**: progetti in corso, task in esecuzione/pronti/da controllare, agenti al lavoro, worker attivi.
- **Progetti attivi** con avanzamento, **Agenti** (stati e chi sta lavorando a quale task), **Provider AI** (RPM, coda, 429, fallimenti, token, risposte troncate), **Ultime attività**.

---

## 6. Provider AI

Pagina: **Provider AI** (solo admin per le modifiche). Tutte le richieste di tutti gli agenti passano da un **unico punto** (Provider Manager): nessun agente chiama direttamente le API.

### 6.1 API key
- Aggiungi una o più chiavi (`nvapi-…`) con un nome e, se vuoi, un limite RPM proprio.
- Sono **cifrate nel database** (AES-256-GCM con la `APP_KEY` di `.env`) e **non tornano mai al browser**: vedi solo gli ultimi 4 caratteri.
- Puoi attivare/disattivare, **sbloccare** (se in pausa dopo un 429) o eliminare una chiave. Con più chiavi i limiti sono indipendenti e le richieste ruotano.

### 6.2 Modelli
- **«Scarica elenco modelli»** legge l'elenco dal provider. Poi **attivi** quelli da usare.
- Per ogni modello imposti: **uso** (general, code, reasoning, fast), **contesto** e **output massimo** (il provider non li fornisce: se li inserisci, le richieste troppo grandi vengono bloccate *prima* dell'invio) ed eventualmente un **RPM** proprio.
- Gli ID dei modelli non sono scritti nel codice.

### 6.3 Limiti e tentativi
Valori iniziali **prudenti, non quote garantite**: 30 RPM, buffer 3 (soglia operativa 27), finestra 60 s, concorrenza 2, 4 retry, ritardo 5→60 s, timeout di inattività 300 s. Verifica i limiti reali del tuo account e modificali qui.

### 6.4 Rate Limiter condiviso
Un solo limitatore per tutti gli agenti e tutti i processi: ogni richiesta ottiene uno «slot» in una transazione sul database. Controlla nell'ordine: pausa dopo 429 → concorrenza → RPM della chiave → RPM del modello. Il limite è in **richieste al minuto**, non sul numero di richieste simultanee.

### 6.5 Coda e priorità
1 Project Manager · 2 bloccanti · 3 correzioni critiche · 4 sviluppo · 5 analisi/revisione · 6 secondarie. Ogni 10 minuti in coda una richiesta guadagna un livello (nessuna resta in attesa all'infinito).

### 6.6 Errori e retry
- **429**: rispetta `Retry-After`, mette la chiave in pausa, ritenta con backoff esponenziale e jitter.
- **5xx, connessione interrotta, risposta vuota/malformata**: ritenta.
- **Timeout**: ritenta **una sola volta** (ripetere subito una richiesta pesante serve di rado).
- **400 sui token, 401/403, 404, errori SSL**: non ritenta, mostra il motivo.
- Dopo i tentativi la richiesta passa a «fallita» e l'errore è nel registro.

### 6.6bis Streaming e timeout (importante)
Le risposte lunghe arrivano in **streaming**: il timeout scatta solo se **non arrivano dati** per il tempo indicato (300 s di default), non quando la risposta *dura* troppo (tetto assoluto 1200 s). Questo evita l'errore `CURL_TIMEOUT … 0 bytes received` con i modelli lenti. Si disattiva con `AI_STREAM=false` in `.env`. Le richieste molto brevi (prova di connessione) restano senza streaming.
Nota: in streaming il provider potrebbe non restituire il conteggio dei token; in tal caso sono **stimati**.

### 6.7 Prova di connessione e monitor
- **Richiesta di prova**: invio reale al modello scelto, passando da coda e limitatore; mostra testo, token, durata, tentativi.
- **Monitor** (si aggiorna ogni 5 s): RPM correnti/soglia, richieste in corso e in coda, errori 429 e fallimenti nelle ultime 24 ore, tempo medio, token in/out, risposte troncate; elenco delle ultime richieste.

---

## 7. Agenti

Pagina: **Agenti**.

### 7.1 L'organico
Premi **«Aggiungi agenti predefiniti»** (admin): crea i 13 ruoli — CEO, Project Manager, Business Analyst, Software Architect, UI/UX Designer, Frontend, Backend, Database Engineer, QA, Code Reviewer, Security Engineer, Bug Hunter, Technical Writer — ciascuno con prompt, competenze e permessi propri (modificabili in `config/agents.php`). Non tocca gli agenti già presenti.

### 7.2 Scheda agente (modificabile dall'admin)
Nome, descrizione, **istruzioni di sistema** (prompt del ruolo), competenze, **modello** (o «Automatico» in base allo scopo), **temperatura**, **output massimo**, **budget di token per task**, **voci di memoria** per richiesta e budget di caratteri, **attivo/disattivo**, **permessi**. Puoi creare agenti nuovi partendo da un ruolo.

### 7.3 Stati
`Libero`, `Al lavoro`, `In attesa`, `Bloccato`, `Errore`, `Offline` (disattivato). Un agente esegue **un solo lavoro alla volta**.

### 7.4 Permessi
Catalogo: richieste AI, lettura/scrittura memoria (agente, progetto, azienda), messaggi tra agenti, creare/aggiornare/assegnare task, domande all'utente, gestione progetti, lettura/ricerca/scrittura/**eliminazione** file, esecuzione di test. Nessun ruolo ha l'eliminazione di file di default.
**Oggi sono applicati**: «richieste AI», la scrittura in memoria e i permessi del **workspace** (leggere, cercare, scrivere, eliminare file). Gli altri (task, messaggi tra agenti, esecuzione di test) sono definiti ma verranno fatti rispettare dai moduli delle fasi successive.

### 7.5 Prova dell'agente
- **Anteprima prompt**: mostra *esattamente* cosa verrebbe inviato (regole comuni + profilo + istruzioni + memoria pertinente + richiesta), con stima dei token, senza inviare nulla.
- **Esegui**: invio reale; mostra risposta, modello, token, memoria usata. Se la risposta è **troncata** dal limite di output lo segnala.
- **Storico attività** per agente; consumo di token per agente nell'elenco.

---

## 8. Memoria

Pagina: **Memoria**. Tre livelli: **agente** (preferenze, competenze, decisioni, procedure, errori, lezioni), **progetto** (requisiti, architettura, decisioni, struttura, dipendenze, convenzioni, stato, problemi), **azienda** (standard, procedure, best practice, template, configurazioni, esperienze; solo admin).
- Crei, modifichi, **archivi** (non cancelli: resta consultabile) e filtri le voci. L'**importanza** va da 1 a 5: **5 = sempre inclusa** nel contesto.
- **Recupero selettivo**: a ogni richiesta l'agente riceve solo le voci pertinenti (parole chiave della richiesta + importanza + recenza + ambito), entro un numero massimo e un budget di caratteri. Non viene mai inviata tutta la memoria.
- **Test di recupero**: simula una richiesta e mostra quali voci verrebbero scelte e con quale punteggio.
- Limiti: il confronto è per parole (niente ricerca semantica); gli agenti non scrivono in memoria da soli (scrivi tu).

---

## 9. Progetti

Pagina: **Progetti** e scheda di ciascun progetto.

### 9.1 Creare un progetto
Dai un nome e descrivi **cosa vuoi realizzare** (almeno 20 caratteri; più sei concreto, meglio è: utenti, funzioni, vincoli). Servono gli agenti predefiniti e un modello attivo.

### 9.2 Il workflow a 12 fasi
Ricezione → Analisi → Progettazione → Pianificazione → Design → Sviluppo → Revisione → Testing → Sicurezza → Correzioni → Validazione → Consegna.
1. Alla creazione partono **3 task**: analisi (Business Analyst) → progettazione (Architect) → pianificazione (Project Manager).
2. Il PM produce un **piano JSON**; il sistema lo valida (ruoli esistenti, dipendenze esistenti **senza cicli**). Se non è valido, il task riprova ricevendo gli errori.
3. **Nessuna fase si salta senza motivo**: design, sviluppo, revisione, testing e sicurezza devono comparire o essere motivate (registrate negli eventi).
4. Se manca, il sistema aggiunge il task di **consegna/validazione**.
5. Il progetto va in **«Attende approvazione»**: leggi il piano e premi **«Approva il piano e avvia»**.
6. I task partono rispettando le dipendenze; quelli indipendenti girano in parallelo (con più worker).
7. **Revisione → correzioni → nuova revisione**: se il Code Reviewer risponde «ESITO: MODIFICHE RICHIESTE», nasce un task di correzione per lo sviluppatore e una nuova revisione (massimo 2 cicli; poi il task si blocca e serve il tuo intervento).
8. Il progetto è **Completato** quando tutti i task non annullati sono completati.

**Regole delle revisioni (0.8.1)**: il revisore deve usare le sezioni *Rilievi bloccanti / importanti / minori / Punti aperti* e dare «MODIFICHE RICHIESTE» **solo** se esiste almeno un rilievo **bloccante** (difetto che rompe il funzionamento o un criterio di accettazione, vulnerabilità, violazione grave di accessibilità). Stile, ottimizzazioni e best practice facoltative sono «importanti» o «minori» e non bloccano. Se il revisore chiede modifiche ma non elenca nessun bloccante, la revisione è considerata **approvata con riserve**. Al programmatore arrivano **solo i bloccanti** (gli altri sono facoltativi) e alla nuova revisione arrivano i bloccanti precedenti da verificare. I cicli massimi sono **3**; se non bastano il task si blocca e puoi scegliere **«Approva comunque (con riserve)»** (il lavoro prosegue, i rilievi restano nel risultato) oppure **«Avvia un altro ciclo di correzioni»**.

**Revisioni e contesto**: un task di revisione, test o sicurezza riceve i risultati da esaminare con un limite di caratteri molto più ampio degli altri (fino a 14.000 per task, 28.000 in totale), sempre contenuto entro la finestra di contesto del modello se l'hai indicata. Se il contenuto viene comunque troncato, al revisore viene detto di **non** chiedere modifiche per questo motivo ma di elencarlo tra i punti aperti.

### 9.3 Stati del progetto
In pianificazione · Attende approvazione · In esecuzione · In pausa · Completato · Annullato. **Pausa**: i task in corso finiscono, nessuno nuovo parte; **Riprendi** ripristina. **Annulla**: annulla i task non iniziati. **Elimina** (solo admin, dall'elenco o dalla scheda del progetto): cancella definitivamente il progetto con task, risultati, comunicazioni, avvisi e memoria di progetto; non si può fare se ci sono task in esecuzione (annulla e attendi). Lo storico dei consumi di token resta, senza il collegamento al progetto.

### 9.4 Task
**Numerazione**: i task sono numerati **per progetto** (#1, #2, #3…): ogni nuovo progetto riparte da #1. L'identificativo interno globale non compare più nell'interfaccia. Quando aggiungi un task a mano, le dipendenze si indicano con questi numeri. (I messaggi ed eventi già scritti prima dell'aggiornamento conservano la vecchia numerazione.)

Stati: In attesa (dipendenze), Pronto, In corso, **Bloccato** (serve te), **Da approvare**, Fallito, Annullato, Completato. Per ogni task vedi agente, fase, priorità, dipendenze (da cosa dipende / cosa sblocca), tentativi, **risultato**, registro e storico dei tentativi.
- **Retry automatico**: fino a 3 tentativi con attesa crescente; poi *Fallito* e un avviso al PM.
- **Bloccato**: serve il tuo intervento; il **motivo è scritto** sotto il titolo del task (e nella tabella). Motivi possibili:
  - *Risposta ancora incompleta dopo 3 continuazioni automatiche*: la risposta è stata interrotta dal limite di output. Il sistema ora **continua da solo** (fino a 3 richieste brevi che ripartono dalla fine del testo e uniscono i pezzi). Se non basta: alza «Output massimo» dell'agente (Agenti) o suddividi il task, poi **Riprova**.
  - *La revisione continua a richiedere modifiche dopo il numero massimo di cicli* (3): leggi i rilievi bloccanti rimasti e scegli «Approva comunque (con riserve)» oppure «Avvia un altro ciclo di correzioni».
  - *Il modello ha esaurito i token di output senza produrre una risposta utile*: di solito un modello di **ragionamento** che «pensa» troppo a lungo. Alza «Output massimo» dell'agente o assegnagli un modello non di ragionamento (Agenti → Modello).
  - *Contesto stimato oltre il budget per task*: alza il budget dell'agente o riduci il lavoro.
  - *Nessun modello attivo / agente disattivato / permesso mancante*: correggi in Provider AI o Agenti.
- **Interventi tuoi**: Riprova, **Rielabora il risultato salvato** (su una pianificazione fallita: rilegge il JSON già prodotto dal PM con il parser tollerante, **senza nuove chiamate al modello**), **Incolla un piano JSON a mano**, **Riesegui** (per un task già completato ma inutilizzabile: i task che dipendono da lui e non sono ancora partiti aspettano il nuovo risultato), Annulla, Riassegna, cambia priorità, **Aggiungi un task a mano** (con dipendenze controllate contro i cicli), Approva / **Respingi con feedback** (per i task che richiedono approvazione).

### 9.5 Cosa riceve un agente per un task
Richiesta originale + tue note recenti + sintesi del piano + descrizione del task + **solo i risultati dei task da cui dipende** (con limiti di lunghezza e segnalazione del troncamento). Niente cronologie intere.

### 9.6 Conversazione con il Project Manager
Nella scheda del progetto puoi scrivere al PM: **risponde** (richiesta reale) ma **non modifica il piano**. Le tue note vengono passate agli agenti nei task successivi.

### 9.7 Comunicazioni tra agenti
Messaggi persistenti dei tipi: assegnazione, aggiornamento, domanda, risposta, revisione, bug, richiesta di approvazione, approvazione, rifiuto, decisione tecnica, blocco, report di completamento. Quelli **con te** e quelli **interni** sono separati. Oggi li genera il motore (assegnazioni, report, blocchi, esiti di revisione, approvazioni). Gli agenti **non** si pongono ancora domande da soli durante un task: collaborano passandosi i risultati.

---

### 9.8 Dopo la consegna: riaprire il progetto e chiedere modifiche al PM
- **Riapri il progetto**: su un progetto «Completato» o «Annullato» compare il pulsante **Riapri il progetto**. **Aggiungere un task a mano** o **Rieseguire** un task su un progetto completato lo **riapre da solo** (su uno annullato va riaperto prima).
- **Avvisare il PM**: scrivi nella chat della scheda progetto cosa non va o cosa vuoi migliorare e premi **«Chiedi modifiche al PM»** (il pulsante «Invia» serve solo per fare domande). Il PM legge lo stato reale del progetto (task, file del workspace) e risponde con **una domanda** (se gli manca un'informazione indispensabile) oppure con una **proposta di nuovi task**: correzioni (fase «Correzioni»), nuove funzioni (fase «Sviluppo»), seguite da revisione e test; i nuovi task possono dipendere da quelli già esistenti.
- **Proposte del Project Manager**: compaiono nell'omonima sezione, con l'elenco dei task. **Nessun task parte senza la tua approvazione**: «Approva e crea i task» li crea (e riapre il progetto se era concluso), «Scarta» la elimina. Arriva anche un avviso (§14) e compare nella Panoramica.
- Le proposte non valide (JSON difettoso) non creano nulla: il PM te lo comunica in chat e puoi riformulare la richiesta.

---

## 10. Workspace (file reali)

Ogni progetto ha una cartella di lavoro vera: `workspace\project-N\source\` dentro la cartella dell'app. I file sono **file veri** (li puoi aprire con qualunque editor) e in più ogni modifica è una **versione** registrata nel database. La cartella non è raggiungibile dal browser e il codice dei file **non viene mai eseguito**.

### 10.1 Come lavorano gli agenti
- **Chi può cosa**: sviluppatori (Frontend, Backend, Database), Bug Hunter, Technical Writer, Analista, Architect e Designer possono **scrivere**; QA, Revisore, Sicurezza, PM e CEO **leggere/cercare**; nessuno può **eliminare** di default. Si cambia in Agenti → Permessi.
- **Cosa vede l'agente**: l'elenco dei file del progetto e il **contenuto reale** dei file prodotti dai task da cui dipende (così il revisore legge il codice vero, non un riassunto), entro i limiti di contesto.
- **Come scrive**: con comandi all'inizio di riga nella risposta: `@@@ FILE percorso` … `@@@ END` (file completo), `@@@ PATCH percorso` con `@@@ FIND` / `@@@ REPLACE` (modifica puntuale: il testo da trovare deve comparire **una sola volta**), `@@@ DELETE percorso`. Il protocollo gli viene spiegato in ogni task.
- **Come legge**: `@@@ READ percorso`, `@@@ LIST cartella`, `@@@ SEARCH testo`: il sistema risponde e l'agente prosegue (fino a 3 giri).
- **Tutto o niente**: le scritture di una risposta vengono controllate **tutte prima** e applicate **insieme** (staging → verifica → promozione); se una è rifiutata non cambia nulla.
- **Cosa viene controllato**: percorso (relativo, senza `..`, solo lettere/numeri/`.`/`-`/`_`, niente file nascosti come `.htaccess`, niente nomi riservati di Windows), estensione (php, js, mjs, css, html, htm, json, md, txt, sql, xml, yml, yaml, csv, svg), dimensione (500 KB per file, 2000 file e 50 MB per progetto), **sintassi PHP** e **JSON** (analizzata senza eseguire), segnaposto di omissione («// … resto del codice»), **sovrascritture sospette** (un file esistente sostituito da uno molto più corto), blocchi non chiusi (risposta troncata).
- **Se viene rifiutato**: il task riprova (fino a 3 volte) e riceve il motivo preciso; tutto è nel **registro delle operazioni**.
- **Un task di sviluppo o correzione deve scrivere almeno un file**: se la risposta non contiene comandi validi il tentativo fallisce (con l'inizio della risposta nel messaggio) invece di essere dato per completato.
- Per i file di JavaScript, CSS, HTML e SQL non c'è controllo di sintassi (nessuno strumento esterno): li verificherà la Fase 8.

### 10.2 La pagina Workspace
Si apre dal menù laterale (indirizzo `/files`: il nome `workspace` è riservato alla cartella dei file, che il server blocca).
- Scegli il **progetto**; a sinistra l'albero dei file (con versione e autore) e la **ricerca** nel testo; si aggiorna da solo mentre gli agenti lavorano.
- **Visualizzatore** con numeri di riga. **Modifica**: area di testo, salva come **nuova versione** (con nota facoltativa); il salvataggio rifiuta errori di sintassi PHP/JSON.
- **Cronologia**: tutte le versioni con operazione, autore, task e data; **Vedi** una versione, **Confronta con l'attuale** (righe aggiunte/rimosse con contesto), **Ripristina** (crea una nuova versione, la storia non si perde).
- **Scarica** un file, **Scarica tutto (ZIP)** (richiede `extension=zip` in php.ini, attiva di default in XAMPP), **Nuovo file** a mano, **Elimina** (solo admin: resta nella cronologia e si ripristina).
- **File modificato a mano su disco**: se cambi un file con un editor esterno compare un avviso e il pulsante **«Registra la modifica su disco»** lo salva come nuova versione.
- **Operazioni sui file**: tabella di tutto ciò che è stato tentato, anche i **rifiuti** con il motivo: è il primo posto dove guardare se un agente «non riesce a scrivere».
- Eliminando un progetto si elimina anche la sua cartella.

---

## 11. Esportazioni

Pulsanti di download (file nel formato indicato; i CSV usano `;` e UTF-8 con BOM, aperti correttamente da Excel; le celle che iniziano con `=`, `+`, `@` sono neutralizzate):
| Cosa | Dove | Formato |
|---|---|---|
| Eventi (attività) | Attività (rispetta il filtro progetto) | CSV, JSON |
| Comunicazioni | Attività (filtro progetto e tipo) | CSV, JSON |
| Log di sistema | Impostazioni → Log (admin) | CSV, JSON |
| Richieste AI (stato, token, durata, errori) | Provider AI | CSV |
| Configurazione degli agenti (prompt, permessi, parametri; nessun segreto) | Agenti (admin) | JSON |
| Memoria | Memoria | JSON |
| Report del progetto (richiesta, piano, task, risultati, conversazione, eventi, file) | Scheda progetto | Markdown, JSON |
| Risultato di un task | Dettaglio del task | Markdown |
| File di un progetto | Workspace | file singolo, ZIP |

---

## 12. Motore e worker

I task vengono eseguiti da **worker**. Pannello **Motore** nelle pagine Progetti e Progetto:
- **Avvia worker in background**: lancia `php.exe` di XAMPP (1–3 worker); continuano anche se chiudi il browser. Log in `storage/logs/worker-N.log`. Si fermano da soli dopo 6 ore, su richiesta («Ferma i worker») o dopo troppi errori.
- **Esegui dal browser**: il motore gira da quella pagina finché resta aperta (un task alla volta).
- **Recupero**: un worker senza segnale da 7 minuti è «non risponde»; un task rimasto in corso oltre 10 minuti (senza dati dal modello) torna in coda **se ha ancora tentativi disponibili**, altrimenti passa a «Fallito» (non gira più all'infinito). Durante lo streaming il task rinnova il proprio «lease», quindi i task lunghi non vengono scambiati per bloccati.
- Più worker = più agenti in parallelo, ma il **Rate Limiter** resta il tetto comune.
- Se «Avvia worker» non funziona (funzioni disabilitate o php.exe non trovato) usa «Esegui dal browser» oppure imposta `PHP_CLI_PATH` in `.env`.
- **Riavvio automatico**: premendo «Avvia worker» l'app mantiene quel numero di worker attivi. Se uno si ferma (errore, 6 ore di attività, riavvio del PC) viene rimpiazzato **finché ci sono task da eseguire**. Il controllo gira da ogni pagina aperta, dai worker ancora vivi e, se lo installi, dal watchdog (sotto). Si disattiva con «Ferma i worker» o dal menù «Riavvio automatico». Tetto di sicurezza: dopo 6 riavvii in un'ora si ferma e ti avvisa (avviso «Worker instabili»), per evitare cicli di crash.
- **Rilevamento**: un worker è considerato morto dopo 2 minuti senza segnale (il segnale arriva anche mentre aspetta il modello); un task orfano torna in coda dopo 5 minuti, se ha ancora tentativi.
- **Rimuovere worker dall'elenco**: «Rimuovi» accanto a un worker fermato o che non risponde, oppure «Rimuovi dall'elenco i worker fermati». Un worker attivo va prima fermato. Quelli fermati da più di un giorno spariscono da soli. La colonna «Task in corso» mostra il numero del task **nel suo progetto** e il nome del progetto.
- **Watchdog facoltativo (anche a browser chiuso e senza nessun worker vivo)**: fai doppio clic su `scripts\windows\installa-watchdog.bat`: crea un'attività pianificata di Windows che ogni 5 minuti controlla i worker e li riavvia se servono (per toglierla: `rimuovi-watchdog.bat`). Se XAMPP non è in `C:\xampp`, correggi il percorso nel file con il Blocco note.

---

## 13. Attività

Pagina **Attività**: registro eventi in tempo reale (creazioni, avvii, completamenti, retry, blocchi, fasi saltate, piani pronti…) e **comunicazioni** (tra agenti/sistema, con te, o tutte), filtrabili per progetto. Aggiornamento ogni 4 secondi (polling).

---

## 14. Avvisi e suoni

Quando serve te, l'app ti avvisa. **Cosa genera un avviso**: un **piano da approvare**, un **risultato da approvare** (task con approvazione), un **task fallito**, un **task bloccato**; a progetto completato arriva un avviso solo informativo (senza suono).

**Come ti avvisa** (tutto configurabile in Impostazioni → Avvisi e suoni):
1. **Nel browser**, con una qualsiasi pagina dell'app aperta: suono (due note per le approvazioni, tre note gravi per i problemi), **notifica del desktop** (attivala con un clic: il browser chiede il permesso) e un riquadro nell'angolo. Il pulsante **Avvisi** in alto mostra quanti ne hai da leggere e il titolo della scheda diventa «(2) …».
2. **Sul PC, anche a pagina chiusa** (solo Windows): se il browser non può suonare (pagina chiusa o audio non ancora sbloccato) il beep lo emette il PC stesso, tramite il worker o l'app. Non suona due volte: se il browser sta già riproducendo l'audio, il PC resta zitto.
3. **Promemoria**: l'avviso si ripete ogni N minuti (3 di default, 0 = mai) finché non lo leggi o lo risolvi.

Un avviso si considera risolto quando approvi il piano o il task, premi «Riprova», oppure quando **apri il progetto** (l'apertura vale come presa visione). «Segna tutti come letti» li azzera.

**Da sapere**
- I browser consentono l'audio solo dopo un'interazione con la pagina: se dopo aver riaperto l'app compare **«Attiva i suoni»**, basta un clic. Se hai lasciato la pagina aperta e sei andato via dopo aver cliccato, suona.
- Se chiudi il browser, il suono sul PC arriva **solo se almeno un worker è attivo** (o se qualcuno usa l'app). Senza worker non c'è nessun processo che controlli lo stato.
- **Non esistono** notifiche sul telefono, e-mail o messaggi: il suono esce dalle casse del PC. Se ti serve anche quello è una funzione da aggiungere (ad esempio un messaggio Telegram), ma richiede un account/bot esterno.
- Pulsanti di prova: suono nel browser, suono di problema, suono sul PC.

---

## 15. Impostazioni

- **Password**: cambio della tua password.
- **Ambiente** (admin): versioni, estensioni PHP, database, aggiornamenti in sospeso, `APP_KEY`, percorso di `php.exe`, certificati SSL, permessi di scrittura, streaming.
- **Log di sistema** (admin): ultimi eventi per livello; clic sul riferimento per vedere contesto e stack trace. Ogni errore mostrato a schermo ha un riferimento (`ref`) cercabile qui.

---

## 16. Usare bene il sistema (e spendere meno)

- Ogni task è una richiesta reale: un progetto di 10–15 task consuma molti token. **Prova con un progetto piccolo**.
- Descrivi bene l'obiettivo: meno ambiguità = meno task inutili.
- Controlla il **piano** prima di approvare: è il momento giusto per annullare task superflui.
- Imposta **contesto/output massimo** dei modelli e un **budget per task** per evitare richieste enormi.
- I modelli lenti o «reasoning» sono adatti ad Architect/PM; per codice e documentazione scegline di più veloci (campo *uso* dei modelli e *scopo preferito* dell'agente).

---

## 17. Risoluzione dei problemi

| Sintomo | Causa probabile | Cosa fare |
|---|---|---|
| Mi chiede di creare un profilo dopo un aggiornamento | `.env` perso o database spento | §2.3: avvia MySQL; oppure `/setup` → «Ho già un database installato» |
| «Database non raggiungibile» | MySQL spento o password errata in `.env` | Avvia MySQL da XAMPP; se serve «Cambia i dati del database» |
| Pagine con errore dopo un aggiornamento | Migrazioni da applicare | Banner giallo → «Applica aggiornamenti» |
| `CURL_TIMEOUT … 0 bytes received` | Modello lento; senza streaming il server non invia nulla fino alla fine | Aggiornato: streaming attivo. Se persiste: modello più veloce, ridurre «Output massimo», aumentare il timeout di inattività in Provider AI |
| Errore SSL / certificato | CA bundle non configurato | `curl.cainfo` in `php.ini` oppure `AI_CA_BUNDLE` in `.env` |
| `429` frequenti, chiave «in pausa» | Limite RPM del provider | Abbassa RPM/concorrenza in Provider AI, aggiungi chiavi, attendi; «Sblocca» solo se sai che è passato |
| Task «Pronto» che non parte | Nessun worker | Motore → «Avvia worker» o «Esegui dal browser» |
| Il worker si ferma e non riparte | Riavvio automatico disattivato, nessun lavoro in coda, oppure tetto di 6 riavvii/ora raggiunto | Menù «Riavvio automatico» nel pannello Motore; controlla `storage/logs/worker-N.log`; installa il watchdog |
| Task di Revisione «Bloccato» con tutte le dipendenze completate | Di solito la risposta del revisore troncata (elenchi lunghi) | Aggiornato: continuazione automatica e output predefinito più alto; se persiste leggi il motivo sotto il titolo del task |
| Il worker non si avvia | `popen`/`exec` disabilitate o php.exe non trovato | Impostazioni → Ambiente; `PHP_CLI_PATH` in `.env`; altrimenti motore dal browser |
| Task «Bloccato: risposta troncata» | Output massimo troppo basso | Alza «Output massimo» dell'agente (Agenti) e premi Riprova |
| Task «Piano non valido» | Il PM ha violato il formato | Riprova automatica con gli errori; dopo 3 tentativi «Riprova» o aggiungi task a mano |
| «Nessun modello attivo» | Nessun modello abilitato | Provider AI → attiva un modello |
| Le API key non si leggono più | `APP_KEY` cambiata/persa | Reinserisci le chiavi |
| Un task di revisione resta «in corso» per ore, tentativi oltre il massimo (es. 9/3) | Bug corretto in 0.6: la revisione che chiedeva modifiche provava a creare una dipendenza circolare e il task veniva ripreso all'infinito | Aggiorna e applica gli aggiornamenti: i task rimasti in loop diventano «Fallito»; premi **Riprova** |
| Nessun suono quando arriva un avviso | Audio del browser non sbloccato, pagina chiusa, suono disattivato | Clicca «Attiva i suoni»; Impostazioni → Avvisi → prova i suoni; per pagina chiusa serve un worker attivo e Windows |
| Il suono sul PC non parte | PowerShell/`popen` bloccati, nessun worker, browser già in riproduzione | «Prova suono sul PC» in Impostazioni; controlla `disable_functions` in php.ini |
| Un task ripete le revisioni senza fine | Il revisore riceve contesto troncato | Ora le revisioni vedono più codice e non chiedono modifiche per il troncamento; imposta la finestra di contesto del modello per un controllo preciso |
| «Operazioni sui file rifiutate» nel task | Sintassi PHP/JSON errata, patch ambigua o non trovata, permesso mancante, sovrascrittura sospetta | Il motivo è nel task e in Workspace → Operazioni sui file; il task riprova da solo con il motivo; se non converge, correggi a mano e usa Riprova |
| Avviso «il file su disco è diverso» | File modificato a mano fuori dall'app | «Registra la modifica su disco» |
| «Scarica tutto (ZIP)» non funziona | Estensione zip disattivata | `extension=zip` in php.ini, riavvia Apache |
| Pagina Workspace: «Forbidden» | Versioni precedenti: l'indirizzo `/workspace` coincideva con la cartella bloccata | Aggiornato: la pagina è su `/files` |
| Task di sviluppo «completato» ma senza file (nessun evento «file aggiornati») | Risposta del modello senza comandi `@@@ FILE` validi (versioni precedenti lo davano per completato) | Aggiornato: ora fallisce con un messaggio. Per i task già completati usa **Riesegui** |
| «Piano non valido: JSON non valido: Syntax error» | Il PM ha prodotto un JSON con errori (virgole finali, a capo o virgolette non escapate nelle stringhe, commenti) oppure troncato | Aggiornato: il parser ripara da solo questi errori e il messaggio mostra inizio/fine del JSON. Sul task fallito premi **Rielabora il risultato salvato** (nessun costo) oppure **Incolla un piano JSON a mano**. Se il JSON è troncato: alza «Output massimo» del PM o chiedi un piano più compatto |
| «Riesegui» o «Aggiungi task» non funzionano a progetto concluso | Versioni precedenti: i progetti conclusi erano bloccati | Aggiornato: lo riaprono da soli; c'è anche «Riapri il progetto» |
| «Blocco FILE/PATCH ... non chiuso con "@@@ END": la risposta sembra interrotta» ma il risultato sembra completo (finisce con una frase di chiusura, non a metà frase) | Il modello ha scritto tutto il contenuto ma si è dimenticato di scrivere `@@@ END` alla fine; prima della 0.9.1 questo faceva scartare l'intero file | Aggiornato: se il provider conferma che il modello ha finito di sua iniziativa (non per il limite di token), il blocco viene chiuso automaticamente senza perdere il contenuto. Se succede ancora con questo identico messaggio, il file **era davvero troncato dal limite di token**: alza «Output massimo» dell'agente |
| Un task di sviluppo fallisce con «nessun file scritto», e l'inizio della risposta è solo `@@@ LIST .` (o simile) | L'agente ha richiesto di nuovo l'elenco dei file già fornito nel contesto, invece di scrivere, e lo ha ripetuto più volte senza mai arrivare al dunque | Aggiornato: l'elenco completo viene segnalato come "già fornito"; se l'agente chiede due volte la stessa cosa il sistema lo forza a scrivere subito al giro successivo invece di continuare a concedergli altri giri di lettura. Se fallisce comunque, premi Riprova: capita più spesso con modelli piccoli o poco rispettosi delle istruzioni |
| Pagina bianca / errore 500 | Errore PHP | Impostazioni → Log di sistema (cerca il `ref`), oppure `C:\xampp\apache\logs\error.log` |

---

## 18. Sicurezza e dati

- Tutto resta **sul tuo computer**; escono verso internet solo le richieste al provider AI.
- API key cifrate nel database; la chiave di cifratura è in `.env`. Mai nel browser.
- Password con `password_hash`; sessioni sicure; protezione **CSRF** su ogni azione che modifica dati; query PDO parametrizzate; output sempre escapato.
- `.htaccess` blocca l'accesso web a `.env`, `app/`, `config/`, `database/`, `storage/`, `workspace/`.
- L'installazione e il ricollegamento del database sono consentiti **solo da localhost**.
- Se in futuro esponi l'app oltre il tuo PC: usa HTTPS, cambia le impostazioni di sessione sicura e rivedi i permessi.

---

## 19. Cosa non c'è ancora

- **Checkpoint e generazione a blocchi** dei file molto lunghi, Context Manager completo → Fase 6 (oggi: continuazione automatica del testo e limite di 500 KB per file). Scelta di progetto: **nessun Monaco, nessun Git, nessuna dipendenza esterna**: editor e versionamento sono interni.
- **Ripresa automatica delle risposte troncate**, generazione a blocchi, Context Manager completo → Fase 6.
- **Dashboard completa** (grafici, costi, report, esportazioni, SSE) → Fase 7 (la piattaforma attuale ne è la base).
- **Test ed esecuzione del codice generato**, sandbox, analisi di sicurezza automatica → Fase 8 (senza Docker l'isolamento sarà limitato).
- Avvisi su telefono, e-mail o messaggistica (oggi solo suono e notifiche sul PC);
- Gestione di più utenti da interfaccia; domande agente→agente avviate dagli agenti; azioni del PM da chat oltre alle proposte di task (annullare o riassegnare); template di progetto.

---

## 20. Glossario

- **Agente**: istanza operativa con ruolo, prompt, modello e permessi.
- **Task**: unità di lavoro assegnata a un agente, con dipendenze.
- **DAG**: grafo delle dipendenze senza cicli.
- **Worker**: processo che prende i task pronti e li esegue.
- **Lease**: «prenotazione» di un task da parte di un worker; si rinnova mentre il lavoro procede.
- **RPM**: richieste al minuto consentite dal provider.
- **Streaming**: risposta ricevuta a pezzi mentre il modello la genera.
- **Troncata**: risposta interrotta dal limite di token di output.
- **Migrazione**: aggiornamento versionato della struttura del database.
- **ref**: codice di riferimento di un errore, cercabile nei log.

---

## 21. Altri documenti

`docs/ARCHITECTURE.md` (decisioni e ambiguità), `docs/WORKFLOW.md` (orchestrazione), `docs/AGENTS.md`, `docs/PROVIDERS.md`, `docs/RATE_LIMITING.md`, `docs/DATABASE.md`, `docs/STATUS.md` (stato aggiornato), `CHANGELOG.md`.
