<header class="masthead">
  <h1>Guida: errori, limiti e consigli</h1>
  <p class="lead">Una pagina sola per capire perché qualcosa non funziona, cosa manca ancora nel progetto e come ottenere risultati migliori dagli agenti.</p>
</header>

<section class="block" aria-labelledby="err-title">
  <h2 id="err-title">Risoluzione dei problemi più comuni</h2>
  <p class="hint">Se vedi un messaggio di errore a schermo, cercalo (anche in parte) qui sotto.</p>
  <div class="tablewrap">
    <table>
      <thead><tr><th>Sintomo</th><th>Causa probabile</th><th>Cosa fare</th></tr></thead>
      <tbody>
        <tr><td>Mi chiede di creare un profilo dopo un aggiornamento</td><td><code>.env</code> perso o database spento</td><td>Avvia MySQL da XAMPP; oppure vai in /setup e scegli «Ho già un database installato»</td></tr>
        <tr><td>«Database non raggiungibile»</td><td>MySQL spento o password errata in <code>.env</code></td><td>Avvia MySQL da XAMPP; se serve, «Cambia i dati del database» in /setup</td></tr>
        <tr><td>Pagine con errore dopo un aggiornamento</td><td>Migrazioni del database da applicare</td><td>Banner giallo in alto → «Applica aggiornamenti»</td></tr>
        <tr><td>Timeout / «0 bytes received» con un modello lento</td><td>Il modello ci mette molto a rispondere</td><td>Scegli un modello più veloce, riduci «Output massimo» dell'agente oppure aumenta il timeout in Provider AI</td></tr>
        <tr><td>Errore SSL / certificato</td><td>CA bundle non configurato su Windows</td><td>Imposta <code>curl.cainfo</code> in php.ini oppure <code>AI_CA_BUNDLE</code> in .env</td></tr>
        <tr><td>Errori 429 frequenti, chiave «in pausa»</td><td>Limite di richieste al minuto superato</td><td>Abbassa RPM/concorrenza in Provider AI, aggiungi un'altra chiave, oppure attendi</td></tr>
        <tr><td>Un task «Pronto» non parte mai</td><td>Nessun worker attivo</td><td>Nel pannello Motore: «Avvia worker in background» o «Esegui dal browser»</td></tr>
        <tr><td>Il worker si ferma e non riparte</td><td>Riavvio automatico disattivo, nessun lavoro in coda, oppure limite di 6 riavvii/ora raggiunto</td><td>Controlla il menù «Riavvio automatico» nel pannello Motore e <code>storage/logs/worker-N.log</code></td></tr>
        <tr><td>Task «Bloccato: risposta troncata»</td><td>«Output massimo» dell'agente è troppo basso per quel task</td><td>Alza «Output massimo» in Agenti e premi «Riprova» (se aveva già scritto dei file, questi restano salvati)</td></tr>
        <tr><td>Task «Piano non valido»</td><td>Il Project Manager ha prodotto un JSON malformato</td><td>Il sistema ritenta da solo con gli errori; dopo i tentativi, prova «Riprova» o «Incolla un piano JSON a mano»</td></tr>
        <tr><td>«Nessun modello attivo»</td><td>Nessun modello abilitato in Provider AI</td><td>Provider AI → attiva almeno un modello</td></tr>
        <tr><td>Le API key non si leggono più</td><td><code>APP_KEY</code> cambiata o persa</td><td>Reinserisci le chiavi in Provider AI</td></tr>
        <tr><td>«Operazioni sui file rifiutate» nel task</td><td>Sintassi PHP/JSON errata, patch ambigua, permesso mancante, sovrascrittura sospetta</td><td>Il motivo preciso è nel task e in Workspace → Operazioni sui file; il tentativo successivo lo riceve e di solito si corregge da solo</td></tr>
        <tr><td>Nessun suono quando arriva un avviso</td><td>Audio del browser non sbloccato, pagina chiusa, suono disattivato</td><td>Clicca «Attiva i suoni»; Impostazioni → Avvisi → prova i suoni</td></tr>
        <tr><td>Pagina bianca / errore 500</td><td>Errore PHP imprevisto</td><td>Impostazioni → Log di sistema, cerca il codice «ref» mostrato nell'errore</td></tr>
      </tbody>
    </table>
  </div>
  <p class="hint">Elenco completo e più dettagliato: <code>GUIDA.md</code> nella cartella del progetto.</p>
</section>

<section class="block" aria-labelledby="road-title">
  <h2 id="road-title">Cosa manca ancora (prossime fasi)</h2>
  <p class="hint">Il progetto è utilizzabile ma non è "finito": ecco cosa non c'è ancora, in ordine di impatto.</p>

  <div class="roadmap-group">
    <h3>1. Collaudo automatico</h3>
    <ul class="checklist">
      <li><span class="box" aria-hidden="true"></span><span>Una pagina «Autotest» che verifichi da sola sintassi, test, schema del database e un progetto di prova minimo.</span></li>
    </ul>
  </div>
  <div class="roadmap-group">
    <h3>2. Protezione dei dati e dei costi</h3>
    <ul class="checklist">
      <li><span class="box" aria-hidden="true"></span><span>Backup e ripristino da interfaccia (oggi va fatto a mano).</span></li>
      <li><span class="box" aria-hidden="true"></span><span>Pulizia automatica di log, richieste AI ed eventi vecchi.</span></li>
      <li><span class="box" aria-hidden="true"></span><span>Un tetto di spesa giornaliero in token, con blocco automatico.</span></li>
    </ul>
  </div>
  <div class="roadmap-group">
    <h3>3. Affidabilità dell'output dei modelli</h3>
    <ul class="checklist">
      <li><span class="box" aria-hidden="true"></span><span>Checkpoint e generazione a blocchi per i file molto lunghi, Context Manager completo.</span></li>
      <li><span class="box" aria-hidden="true"></span><span>Una prova di conformità del modello prima di assegnarlo a un agente.</span></li>
    </ul>
  </div>
  <div class="roadmap-group">
    <h3>4. Verifica del codice generato</h3>
    <ul class="checklist">
      <li><span class="box" aria-hidden="true"></span><span>Oggi si controlla solo la sintassi: nessuno esegue davvero il codice o i test automatici.</span></li>
    </ul>
  </div>
  <div class="roadmap-group">
    <h3>5. Sicurezza e multiutente</h3>
    <ul class="checklist">
      <li><span class="box" aria-hidden="true"></span><span>HTTPS, limite di richieste su tutti gli endpoint, gestione di più utenti da interfaccia.</span></li>
    </ul>
  </div>
  <div class="roadmap-group">
    <h3>6. Operatività</h3>
    <ul class="checklist">
      <li><span class="box" aria-hidden="true"></span><span>Grafici dei costi, aggiornamenti in tempo reale (SSE), avvisi su telefono/e-mail, template di progetto.</span></li>
    </ul>
  </div>
  <p class="hint">Dettagli completi: <code>docs/ROADMAP.md</code>.</p>
</section>

<section class="block" aria-labelledby="tips-title">
  <h2 id="tips-title">Consigli per progetti migliori ed efficienti</h2>
  <div class="tip-grid">
    <div class="tip-card">
      <h3>Prima di approvare il piano</h3>
      <p>Leggi l'elenco dei task: è il momento più economico per togliere task superflui o chiedere al PM di semplificare, prima che consumino token.</p>
    </div>
    <div class="tip-card">
      <h3>Descrivi bene l'obiettivo</h3>
      <p>Una richiesta concreta (utenti, funzioni, vincoli) produce un piano migliore e meno task inutili rispetto a una richiesta vaga.</p>
    </div>
    <div class="tip-card">
      <h3>Scegli il modello giusto per ruolo</h3>
      <p>Modelli "reasoning" per Architect/PM; modelli veloci per Frontend/Backend/Technical Writer. Si imposta in Provider AI (campo "Uso") e in Agenti ("Scopo preferito").</p>
    </div>
    <div class="tip-card">
      <h3>Imposta un budget per task</h3>
      <p>In Agenti puoi limitare i token massimi per task: evita richieste enormi per errore e ti avvisa prima di spendere troppo.</p>
    </div>
    <div class="tip-card">
      <h3>Preferisci task piccoli</h3>
      <p>Task molto grandi hanno più probabilità di essere troncati dal limite di output. Se un task fallisce ripetutamente per questo motivo, suddividilo in due task più piccoli.</p>
    </div>
    <div class="tip-card">
      <h3>Usa la Memoria per gli standard</h3>
      <p>Regole aziendali (convenzioni di codice, stack, stile) messe in Memoria con importanza 5 vengono sempre incluse nel contesto degli agenti, senza doverle ripetere ogni volta.</p>
    </div>
    <div class="tip-card">
      <h3>Comincia in piccolo</h3>
      <p>Prova prima con un progetto semplice: ogni task è una richiesta reale e consuma token veri, anche durante i test.</p>
    </div>
    <div class="tip-card">
      <h3>Controlla «Operazioni sui file»</h3>
      <p>Nella pagina Workspace trovi anche le scritture rifiutate con il motivo: è il primo posto da guardare se un agente "non riesce a scrivere" un file.</p>
    </div>
  </div>
</section>