<header class="masthead">
  <h1>Impostazioni</h1>
  <p class="lead">Il tuo account, lo stato dell'ambiente e i log di sistema. Chiavi API, limiti e modelli sono in Provider AI; agenti e permessi in Agenti.</p>
</header>
<p id="page-error" class="error" role="alert" hidden></p>

<section class="block" aria-labelledby="pw-title">
  <h2 id="pw-title">Password</h2>
  <form id="pw-form" class="grid" novalidate>
    <label>Password attuale<input name="current_password" type="password" autocomplete="current-password" required></label>
    <label>Nuova password (min. 12 caratteri)<input name="new_password" type="password" autocomplete="new-password" minlength="12" required></label>
    <p id="pw-msg" class="hint wide" role="status" hidden></p>
    <div class="wide"><button type="submit" class="primary">Cambia password</button></div>
  </form>
</section>

<section class="block" aria-labelledby="nt-title" id="notif-block" hidden>
  <h2 id="nt-title">Avvisi e suoni</h2>
  <div class="callout"><strong>A cosa serve questa sezione?</strong> Decide come l'app ti avvisa quando serve la tua approvazione o qualcosa è andato storto: un suono nel browser, una notifica del sistema operativo o un beep dal PC anche a pagina chiusa. Se non sai cosa scegliere, lascia tutto acceso: è il comportamento consigliato.</div>
  <p class="hint">Ricevi un avviso quando un piano o un risultato attende la tua approvazione e quando un task fallisce o si blocca. L'avviso si ripete finché non lo leggi o non lo risolvi.</p>
  <form id="nt-form" class="grid" novalidate>
    <label class="check-inline"><input type="checkbox" name="sound"> Suono nel browser (con una pagina dell'app aperta)</label>
    <label class="check-inline"><input type="checkbox" name="desktop"> Notifica del desktop</label>
    <label class="check-inline wide"><input type="checkbox" name="pc_sound"> Suono sul PC anche a pagina chiusa (Windows: lo emette il worker, o l'app stessa, quando il browser non può suonare)</label>
    <label>Volume del suono nel browser<input name="volume" type="range" min="0.1" max="1" step="0.05"></label>
    <label>Ripeti ogni (minuti, 0 = mai)<input name="repeat_minutes" type="number" min="0" max="60"></label>
    <p id="nt-msg" class="hint wide" role="status" hidden></p>
    <div class="wide row">
      <button type="submit" class="primary flat" id="nt-save">Salva</button>
      <button type="button" class="secondary" id="nt-test-browser">Prova suono (browser)</button>
      <button type="button" class="secondary" id="nt-test-problem">Prova suono di problema</button>
      <button type="button" class="secondary" id="nt-test-pc">Prova suono sul PC</button>
      <button type="button" class="secondary" id="nt-desktop">Attiva notifiche del desktop</button>
    </div>
    <p class="hint wide">Perché il browser possa suonare serve un clic qualsiasi sulla pagina dopo averla aperta (regola dei browser); se manca compare il pulsante «Attiva i suoni» in alto. Con il browser chiuso suona il PC (solo se almeno un worker è attivo o stai usando l'app).</p>
  </form>
</section>

<div id="admin-only" hidden>
  <section class="block" aria-labelledby="env-title">
    <h2 id="env-title">Ambiente</h2>
    <div class="callout"><strong>A chi serve questa sezione?</strong> Serve a capire perché qualcosa non funziona (es. "perché l'app non si avvia" o "perché i worker non partono"). Se qui vedi scritto "MANCANTE" o "no", segui l'indicazione accanto oppure mostra questa pagina a chi ti aiuta con l'installazione: non c'è nulla da modificare qui, è solo diagnostica.</div>
    <dl id="env" class="kv"></dl>
    <p id="env-hints" class="hint"></p>
  </section>

  <section class="block" aria-labelledby="log-title">
    <h2 id="log-title">Log di sistema</h2>
    <p class="hint">Qui trovi la "scatola nera" dell'app: ogni errore mostrato a schermo riporta un codice (<code>ref</code>) che puoi cercare in questa tabella per vedere i dettagli tecnici.</p>
    <div class="row"><label class="inline">Livello minimo <select id="log-level"><option value="warning">Avvisi e peggio</option><option value="error">Errori</option><option value="info">Tutto (info)</option></select></label>
      <button type="button" id="log-refresh" class="secondary">Aggiorna</button>
      <a class="btn secondary" id="x-logs" href="#">Esporta CSV</a> <a class="btn secondary" id="x-logs-json" href="#">Esporta JSON</a></div>
    <div class="tablewrap"><table id="logs"><thead><tr><th>Quando (UTC)</th><th>Livello</th><th>Categoria</th><th>Messaggio</th><th>Rif.</th></tr></thead><tbody></tbody></table></div>
    <pre id="log-detail" class="result" hidden></pre>
  </section>
</div>