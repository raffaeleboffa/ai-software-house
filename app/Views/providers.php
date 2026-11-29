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
  <div class="callout"><strong>Cos'è una API key?</strong> È la "password" che permette all'app di usare un servizio AI esterno (qui NVIDIA). La richiedi sul sito del provider e la incolli qui sotto: viene cifrata nel database e non torna mai più visibile per intero, solo gli ultimi 4 caratteri.</div>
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
  <div class="callout warn"><strong>Cosa sono questi limiti?</strong> Servono a non far bloccare il tuo account dal provider per troppe richieste ravvicinate (errore "429"). Se non sai cosa significano, lascia i valori proposti: sono prudenti. Alzali solo se sai che il tuo account AI ha un piano con limiti più alti; abbassali se vedi spesso errori "429" nel Monitor qui sopra.</div>
  <p class="hint">Valori iniziali prudenti, non quote garantite: verifica i limiti reali del tuo account.</p>
  <form id="limits-form" class="grid" novalidate>
    <label>Limite RPM (richieste al minuto consentite)<input name="rpm_limit" type="number" min="1" required></label>
    <label>Buffer di sicurezza (margine sotto il limite)<input name="safety_buffer" type="number" min="0" required></label>
    <label>Finestra (secondi su cui si conta il limite)<input name="window_seconds" type="number" min="10" required></label>
    <label>Richieste contemporanee massime<input name="max_concurrency" type="number" min="1" required></label>
    <label>Tentativi massimi in caso di errore (retry)<input name="retry_max" type="number" min="0" required></label>
    <label>Attesa prima del 1° nuovo tentativo (s)<input name="retry_base_delay_s" type="number" min="1" required></label>
    <label>Attesa massima tra un tentativo e l'altro (s)<input name="retry_max_delay_s" type="number" min="1" required></label>
    <label>Timeout di inattività (s)<input name="request_timeout_s" type="number" min="5" required aria-describedby="to-hint"></label>
    <p id="to-hint" class="hint wide">Con lo streaming è il tempo massimo senza ricevere dati dal modello (non la durata totale della risposta). Un modello lento può aver bisogno di 300 secondi o più.</p>
    <p id="limits-info" class="hint wide"></p>
    <p id="limits-error" class="error wide" role="alert" hidden></p>
    <div class="wide"><button type="submit" class="primary">Salva limiti</button></div>
  </form>
</section>

<section class="block" aria-labelledby="mod-title">
  <h2 id="mod-title">Modelli</h2>
  <div class="callout"><strong>Cosa sono i modelli?</strong> Ogni modello AI ha un costo e una velocità diversi: alcuni sono più adatti a ragionare (es. per l'Architect), altri a scrivere codice velocemente. "Contesto" è quanto testo può leggere in una volta; "Output massimo" è quanto può scrivere in una risposta. Se non sai cosa inserire in questi due campi, lasciali vuoti: l'app resterà prudente.</div>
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