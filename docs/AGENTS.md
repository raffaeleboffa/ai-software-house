# Agenti e memoria

## Agente
Identità (nome, ruolo, descrizione, competenze), istruzioni di sistema, configurazione (modello, scopo preferito, temperatura, output massimo, budget token per task, parametri di memoria), permessi, stato e storico.
Stati: `idle`, `working`, `waiting`, `blocked`, `error`, `offline` (agente disattivato). Un agente esegue **un solo lavoro alla volta**; uno stato "working" più vecchio di 10 minuti è considerato orfano e recuperato.

13 ruoli predefiniti in `config/agents.php` (CEO, Project Manager, Business Analyst, Architect, UI/UX, Frontend, Backend, Database, QA, Code Reviewer, Security, Bug Hunter, Technical Writer), con prompt, competenze e permessi propri. "Aggiungi agenti predefiniti" crea solo ciò che manca; non tocca gli agenti esistenti. Nuovi agenti e ruoli si creano dalla pagina Agenti (solo admin).

## Permessi
Catalogo in `config/agents.php`. Assenza di un permesso = negato. Oggi sono applicati: `ai.request` (esecuzione) e `memory.write.*` (scrittura in memoria). Gli altri (`workspace.*`, `task.*`, `agent.message`, `code.execute`…) sono definiti ma verranno fatti rispettare dai moduli delle Fasi 4-5 che li usano; finché quei moduli non esistono non limitano nulla. `workspace.delete` non è concesso di default a nessun ruolo.

## Esecuzione (`AgentRunner`)
1. verifica agente attivo e permesso `ai.request`;
2. sceglie il modello: quello assegnato se attivo, altrimenti uno attivo con lo scopo preferito, altrimenti il primo attivo;
3. recupera la memoria pertinente (non tutta);
4. compone il prompt: regole comuni + profilo + istruzioni del ruolo + memoria + richiesta (`PromptBuilder`);
5. controlla il budget per task e, nel Provider Manager, la finestra di contesto del modello;
6. invia la richiesta REALE in coda (priorità del ruolo) e attende il risultato;
7. registra stato, storico e uso dei token (per agente in `ai_usage`).

"Anteprima prompt" mostra esattamente cosa verrebbe inviato, senza inviarlo.
Se la risposta è troncata dal limite di output l'esito resta visibile (`OUTPUT_LIMIT_REACHED`); la ripresa automatica è la Fase 6.

## Memoria
Tre ambiti in un'unica tabella (`memory_entries`): **agent** (preferenze, competenze, decisioni, procedure, errori, lezioni), **project** (requisiti, architettura, decisioni, struttura, dipendenze, convenzioni, stato, problemi aperti), **company** (standard, procedure, best practice, template, configurazioni, esperienze). Le voci si archiviano, non si cancellano. Si possono collegare tra loro (`memory_relationships`).

Recupero selettivo (`MemoryRanker`, deterministico, senza AI):
- parole chiave dalla richiesta (senza parole vuote);
- punteggio = corrispondenze (titolo > tag > testo) + importanza + recenza + ambito (memoria dell'agente e del progetto favorita);
- entrano solo voci con almeno una corrispondenza, più quelle di importanza 5 ("sempre incluse");
- limiti per agente: numero massimo di voci e budget di caratteri; ogni voce è troncata a 600 caratteri;
- espansione a 1 salto sulle voci collegate, solo se resta spazio.

Scrittura: gli utenti (operator/admin; l'ambito aziendale solo admin) e gli agenti con il permesso `memory.write.*` (un agente scrive solo nella propria memoria individuale). Gli agenti oggi non scrivono in memoria da soli: l'estrazione automatica di decisioni e lezioni arriva con il workflow (Fase 4).

Limiti noti: il ranking confronta sottostringhe (nessuna lemmatizzazione italiana né ricerca semantica); i progetti non esistono ancora, quindi le voci di progetto si indicano con un ID numerico.
