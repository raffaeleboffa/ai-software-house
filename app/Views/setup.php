<header class="masthead">
  <h1>Installa AI Software House</h1>
  <p class="lead">Se è la prima volta crea il database e l'account amministratore. Se hai già un database con i tuoi dati (ad esempio dopo aver sostituito la cartella), ricollegalo e accedi con il tuo account.</p>
</header>

<p id="state-note" class="error" role="alert" hidden></p>

<section aria-labelledby="req-title" class="block">
  <h2 id="req-title">Controllo dell'ambiente</h2>
  <ul id="requirements" class="checks" aria-live="polite"><li class="check pending">Controllo in corso…</li></ul>
</section>

<form id="setup-form" class="block" novalidate hidden>
  <fieldset class="modes">
    <legend>Cosa vuoi fare?</legend>
    <label class="inline"><input type="radio" name="mode" value="new" checked> Nuova installazione</label>
    <label class="inline"><input type="radio" name="mode" value="connect"> Ho già un database installato: ricollegalo e accedi</label>
  </fieldset>

  <h2>Database</h2>
  <div class="grid">
    <label>Host<input name="db_host" value="127.0.0.1" autocomplete="off" required></label>
    <label>Porta<input name="db_port" type="number" value="3306" min="1" max="65535" required></label>
    <label>Nome del database<input name="db_name" value="ai_software_house" autocomplete="off" required></label>
    <label>Utente<input name="db_user" value="root" autocomplete="off" required></label>
    <label class="wide">Password del database<input name="db_password" type="password" autocomplete="new-password" placeholder="Vuota in XAMPP, se non l'hai cambiata"></label>
  </div>
  <p class="hint" id="db-hint">Se il database non esiste viene creato.</p>

  <div id="key-section" hidden>
    <h2>Chiave di cifratura (facoltativa)</h2>
    <label class="wide">APP_KEY del vecchio file .env<input name="app_key" autocomplete="off" placeholder="base64:…"></label>
    <p class="hint">Serve a rileggere le API key già salvate. Se non ce l'hai, accedi lo stesso e reinserisci le API key in Provider AI.</p>
  </div>

  <div id="admin-section">
    <h2>Amministratore</h2>
    <div class="grid">
      <label>Nome utente<input name="admin_username" autocomplete="username"></label>
      <label>Email<input name="admin_email" type="email" autocomplete="email"></label>
      <label>Password<input name="admin_password" type="password" autocomplete="new-password" minlength="12"></label>
      <label>Ripeti la password<input name="admin_password2" type="password" autocomplete="new-password"></label>
    </div>
    <p class="hint">Almeno 12 caratteri.</p>
  </div>

  <p id="form-error" class="error" role="alert" hidden></p>
  <button type="submit" class="primary" id="setup-btn">Installa</button>
</form>
