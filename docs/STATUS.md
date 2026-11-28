# Stato del progetto

- **Versione**: 0.9.2. Fasi 1-5 scritte; provate in parte su più progetti reali («Snake 3», «2Italia»).
- **Ambiente**: XAMPP (PHP 8.2, MariaDB/MySQL), uso locale, nessun terminale, nessun Docker, nessuna dipendenza esterna.
- **Modifica 0.9.2** (da un caso reale: task #5 «Dati baseline e catalogo problemi», Business Analyst, fallito con l'intera risposta pari a `@@@ LIST .\n@@@ END`):
  - **Causa**: l'agente ha richiesto l'elenco dei file del workspace con `@@@ LIST .`, anche se quell'elenco era già incluso per intero nel suo prompt (sezione "File attualmente nel workspace"); dopo aver ricevuto di nuovo lo stesso elenco ha continuato a chiederlo, usando tutti e 3 i giri di lettura disponibili senza mai scrivere il file richiesto, e il task è fallito senza output.
  - **Correzione**: il protocollo ora dice esplicitamente all'agente che l'elenco è già fornito e di non richiederlo di nuovo; se nonostante questo l'agente chiede due volte di fila esattamente la stessa lettura, il sistema lo riconosce come un ciclo a vuoto e lo costringe a scrivere subito, senza concedere ulteriori giri (risparmiando anche una chiamata al modello, quindi tempo e token). La stessa istruzione forzata si applica anche all'ultimo giro disponibile in generale, non solo in caso di ripetizione.
  - Non è una garanzia assoluta: un modello che ignora le istruzioni può ancora fallire il task, ma il comportamento è adesso quello corretto e più robusto possibile data la natura probabilistica dei modelli.
- **Da fare dall'utente**: aggiornare (nessuna nuova migrazione) e premere «Riprova» sul task #5.
- **Verifica effettuata**: solo bilanciamento parentesi PHP; nuovi test unitari per il riconoscimento delle letture ripetute, non eseguiti (nessun PHP/MySQL nel mio ambiente).
- **Cosa manca per un sistema robusto**: vedi `docs/ROADMAP.md`.
