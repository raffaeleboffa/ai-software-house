# Cosa manca per un sistema davvero robusto

«Perfetto» non esiste in un sistema che dipende da modelli AI: i problemi nuovi emergono dall'uso. Questo elenco è in ordine di **impatto sulla riduzione dei problemi futuri**.

## 1. Collaudo automatico dentro XAMPP (priorità massima)
Tutto il codice è stato scritto senza poterlo eseguire: ogni difetto trovato finora è emerso dall'uso reale. Serve una pagina **Autotest** (Impostazioni) che, nell'ambiente vero: analizza la sintassi di tutti i file PHP, esegue i test unitari, verifica schema del database, migrazioni, estensioni e permessi di scrittura, e fa una prova end-to-end con un progetto minimo (pochi token).

## 2. Protezione dei dati e dei costi
- **Backup e ripristino da interfaccia** (database + `.env` + workspace): oggi dipende da te; perdere `.env` rende illeggibili le API key.
- **Pulizia automatica** (retention) di log, richieste AI, eventi e vecchie versioni dei file: il database cresce.
- **Limite di spesa**: tetto giornaliero di token (con blocco automatico e avviso), oggi si vedono i consumi ma non c'è un freno; stima del costo.

## 3. Affidabilità dell'output dei modelli (dove sono emersi i problemi veri)
- **Fase 6**: checkpoint e generazione a blocchi dei file lunghi, ripresa mirata, Context Manager completo (budget per agente/task, riassunti): oggi limite di 500 KB per file e continuazione testuale.
- **Prova di conformità del modello** prima di assegnarlo a un agente: verifica che rispetti il formato dei comandi sui file e il JSON del piano.
- Rilevamento di risposte «vuote» o degenerate per ogni ruolo (già fatto per sviluppo e limite di token).

## 4. Verifica del codice generato (Fase 8)
Oggi si controlla solo la sintassi PHP/JSON: nessuno verifica che il codice **funzioni**. Senza Docker l'isolamento è limitato: da decidere insieme cosa eseguire (es. `php -l`/test PHP in cartella isolata con timeout) e cosa no.

## 5. Sicurezza (se un giorno non sarà solo locale)
HTTPS, limite di richieste su tutti gli endpoint, registro delle azioni distruttive, gestione utenti e ruoli da interfaccia, rotazione della chiave di cifratura, permessi per agente su task e messaggi (oggi definiti ma non applicati).

## 6. Operatività e usabilità
Dashboard con grafici e costi (Fase 7), aggiornamenti in tempo reale (SSE), avvisi su telefono/e-mail, template di progetto, azioni del PM da chat (annullare, riassegnare), domande tra agenti.

## 7. Manutenibilità
PHPUnit/Composer reali, documentazione `API.md`, `RECOVERY.md`, `SECURITY.md` ancora da scrivere.
