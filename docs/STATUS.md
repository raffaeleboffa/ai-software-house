# Stato del progetto

- **Versione**: 0.8.1. Fasi 1-5 scritte; provate in parte sul progetto «Snake 3» (15 task completati, revisioni in corso).
- **Ambiente**: XAMPP (PHP 8.2, MariaDB/MySQL), uso locale, nessun terminale, nessun Docker, nessuna dipendenza esterna.
- **Modifiche 0.8.1** (da un caso reale: screenshot e risultato del task #27 di «Snake 3»):
  1. **Workspace «Forbidden»**: la pagina era su `/workspace`, indirizzo bloccato dal `.htaccess` perché coincide con la cartella fisica dei file. Ora è su `/files`.
  2. **Revisione bloccata dopo i cicli massimi**: il revisore trattava come «bloccanti» anche questioni di stile (8 → 2 → 1 rilievi nei tre giri: stava convergendo). Ora: esito «modifiche» solo con rilievi bloccanti definiti con precisione; senza bloccanti = approvata con riserve; al programmatore vanno solo i bloccanti; la nuova revisione riceve i bloccanti precedenti; cicli 3; se si blocca ci sono **«Approva comunque (con riserve)»** e **«Avvia un altro ciclo di correzioni»**.
  3. **Task #7-#10 completati senza scrivere file** (risultato «@@@ END», nessun evento di file aggiornati): un task di sviluppo o correzione ora deve scrivere almeno un file, altrimenti fallisce con l'inizio della risposta nel messaggio; le righe `@@@ END` orfane sono ignorate; la continuazione non riparte se il blocco è già chiuso e va a capo prima di un comando; risposta vuota al limite di token (modello di ragionamento) = blocco con spiegazione, non più «completato». Causa esatta non determinabile dai soli allegati: l'ipotesi più probabile è un modello che consuma i token in ragionamento.
  4. **«Riesegui»** per i task già completati ma inutilizzabili (rispetta le dipendenze).
- **Da fare dall'utente su «Snake 3»**: aggiornare, applicare gli aggiornamenti, poi **Riesegui** i task #7, #8, #9, #10 (nell'ordine), e valutare #14/#27 con «Approva comunque». Controllare in Workspace i file `js/*.js`.
- **Verifica effettuata**: solo bilanciamento parentesi PHP e `node --check` sui JS; test unitari scritti (anche per i casi di questo giro), non eseguiti.
- **Non ancora fatto**: Fase 6 (checkpoint/chunk, Context Manager completo), Fase 7 (dashboard completa), Fase 8 (esecuzione/test del codice), Fase 9; azioni del PM da chat; domande agente→agente; gestione utenti da interfaccia; avvisi su telefono/e-mail.
