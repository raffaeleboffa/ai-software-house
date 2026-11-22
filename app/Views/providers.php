<header class="masthead">
  <h1>Provider AI</h1>
  <p class="lead">Chiavi API, limiti di richiesta, modelli e stato della coda. Ogni richiesta degli agenti passa da qui.</p>
</header>

<p id="page-error" class="error" role="alert" hidden></p>

<section class="block" aria-labelledby="mon-title">
  <h2 id="mon-title">Monitor</h2>
  <div id="monitor" class="stats" aria-live="polite"><span class="hint">Caricamento…</span></div>
  <h3>Ultime richieste</h3>
  <p><a class="btn secondary" id="x-ai" href="#">Esporta tutte le richieste AI (CSV)</a></p>
  <div class="tablewrap"><table id="recent"><thead><tr><th>#</th><th>Stato</th><th>Modello</th><th>Tentativi</th><th>Token (in/out)</th><th>Durata</th><th>Errore</th></tr></thead><tbody></tbody></table></div>
</section>

<section class="block" aria-labelledby="keys-title">
  <h2 id="keys-title">API key</h2>
  <p class="hint">Le chiavi vengono cifrate nel database e non tornano mai al browser: vedi solo gli ultimi 4 caratteri.</p>
  <ul id="creds" class="checks"></ul>
  <form id="cred-form" class="grid" novalidate>
    <label>Nome<input name="label" placeholder="es. Chiave principale" required autocomplete="off"></label>
    <label>Limite RPM per questa chiave (facoltativo)<input name="rpm_limit" type="number" min="1" max="10000"></label>
    <label class="wide">API key<input name="api_key" type="password" placeholder="nvapi-…" required autocomplete="off"></label>
    <p id="cred-error" class="error wide" role="alert" hidden></p>
    <div class="wide"><button type="submit" class="primary">Aggiungi chiave</button></div>
  </form>
</section>

<section class="block" aria-labelledby="lim-title">
  <h2 id="lim-title">Limiti e tentativi</h2>
  <p class="hint">Valori iniziali prudenti, non quote garantite: verifica i limiti reali del tuo account.</p>
  <form id="limits-form" class="grid" novalidate>
    <label>Limite RPM<input name="rpm_limit" type="number" min="1" required></label>
    <label>Buffer di sicurezza<input name="safety_buffer" type="number" min="0" required></label>
    <label>Finestra (secondi)<input name="window_seconds" type="number" min="10" required></label>
    <label>Concorrenza massima<input name="max_concurrency" type="number" min="1" required></label>
    <label>Tentativi massimi (retry)<input name="retry_max" type="number" min="0" required></label>
    <label>Ritardo iniziale (s)<input name="retry_base_delay_s" type="number" min="1" required></label>
    <label>Ritardo massimo (s)<input name="retry_max_delay_s" type="number" min="1" required></label>
    <label>Timeout di inattività (s)<input name="request_timeout_s" type="number" min="5" required aria-describedby="to-hint"></label>
    <p id="to-hint" class="hint wide">Con lo streaming è il tempo massimo senza ricevere dati dal modello (non la durata totale della risposta). Un modello lento può aver bisogno di 300 secondi o più.</p>
    <p id="limits-info" class="hint wide"></p>
    <p id="limits-error" class="error wide" role="alert" hidden></p>
    <div class="wide"><button type="submit" class="primary">Salva limiti</button></div>
  </form>
</section>

<section class="block" aria-labelledby="mod-title">
  <h2 id="mod-title">Modelli</h2>
  <p class="hint">Scarica l'elenco dal provider, poi abilita i modelli da usare. Finestra di contesto e output massimo non vengono forniti dal provider: inseriscili tu dalla scheda del modello, cosi' le richieste troppo grandi vengono bloccate prima dell'invio.</p>
  <div class="row">
    <button type="button" id="sync" class="secondary">Scarica elenco modelli</button>
    <input id="model-filter" type="search" placeholder="Filtra per nome" aria-label="Filtra modelli">
  </div>
  <p id="model-info" class="hint"></p>
  <div class="tablewrap"><table id="models"><thead><tr><th>Attivo</th><th>Modello</th><th>Uso</th><th>Contesto</th><th>Output max</th><th>RPM</th></tr></thead><tbody></tbody></table></div>
</section>

<section class="block" aria-labelledby="test-title">
  <h2 id="test-title">Prova di connessione</h2>
  <p class="hint">Invia una richiesta reale al primo modello attivo (o a quello scelto), passando da coda e rate limiter.</p>
  <form id="test-form" class="grid" novalidate>
    <label class="wide">Modello<select name="model_row_id" id="test-model"></select></label>
    <label class="wide">Messaggio<input name="prompt" value="Rispondi con una sola frase: sei operativo?" maxlength="2000"></label>
    <div class="wide"><button type="submit" class="primary" id="test-btn">Invia richiesta di prova</button></div>
  </form>
  <pre id="test-result" class="result" hidden></pre>
</section>
