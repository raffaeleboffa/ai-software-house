<header class="masthead">
  <h1>Agenti</h1>
  <p class="lead">Ogni agente ha ruolo, istruzioni, modello, permessi e una memoria propria. Le esecuzioni sono richieste reali che passano dal Provider AI.</p>
</header>

<p id="page-error" class="error" role="alert" hidden></p>

<section class="block" aria-labelledby="list-title">
  <h2 id="list-title">Organico</h2>
  <div class="row">
    <button type="button" id="seed" class="secondary" hidden>Aggiungi agenti predefiniti</button>
    <button type="button" id="new-agent" class="secondary" hidden>Nuovo agente</button>
  </div>
  <p id="list-info" class="hint"></p>
  <p><a class="btn secondary" id="x-agents" href="#" hidden>Esporta configurazione degli agenti (JSON)</a></p>
  <div class="tablewrap"><table id="agents"><thead><tr><th>Nome</th><th>Stato</th><th>Modello</th><th>Ultima attività (UTC)</th><th>Esecuzioni</th><th>Token in/out</th><th></th></tr></thead><tbody></tbody></table></div>
</section>

<section id="detail" class="block" aria-labelledby="detail-title" hidden>
  <h2 id="detail-title">Agente</h2>
  <form id="agent-form" class="grid" novalidate>
    <label id="role-wrap">Ruolo<select name="role_id" id="role-select"></select></label>
    <label>Nome<input name="name" maxlength="80" required></label>
    <label class="wide">Descrizione<input name="description" maxlength="500"></label>
    <label class="wide">Istruzioni di sistema (prompt del ruolo)<textarea name="system_prompt" rows="10" required></textarea></label>
    <label class="wide">Competenze (separate da virgola)<input name="competencies"></label>

    <label>Modello<select name="model_row_id" id="model-select"></select></label>
    <label>Scopo preferito<select name="preferred_purpose" id="purpose-select"></select></label>
    <label>Temperatura (0-2)<input name="temperature" type="number" step="0.05" min="0" max="2"></label>
    <label>Output massimo (token)<input name="max_output_tokens" type="number" min="64"></label>
    <label>Budget per task (token, vuoto = nessuno)<input name="token_budget_task" type="number" min="500"></label>
    <label>Voci di memoria per richiesta<input name="memory_top_k" type="number" min="0" max="20"></label>
    <label>Budget memoria (caratteri)<input name="memory_char_budget" type="number" min="0" max="20000"></label>
    <label class="check-inline"><input type="checkbox" name="is_active" id="active-box"> Agente attivo</label>

    <fieldset class="wide"><legend>Permessi e strumenti autorizzati</legend><div id="perms" class="perms"></div>
      <p class="hint">Senza un permesso l'agente non può usare la funzione corrispondente. «Eliminare file» è un'azione distruttiva: concedila solo se serve.</p></fieldset>

    <p id="form-error" class="error wide" role="alert" hidden></p>
    <div class="wide row"><button type="submit" class="primary" id="save-btn">Salva</button></div>
  </form>

  <div id="run-panel">
    <h3>Prova l'agente</h3>
    <form id="run-form" class="grid" novalidate>
      <label class="wide">Richiesta<textarea name="message" rows="4" maxlength="20000" placeholder="Es. Riassumi in 5 punti i requisiti di una piattaforma per prenotazioni di un ristorante."></textarea></label>
      <div class="wide row"><button type="button" id="preview-btn" class="secondary">Anteprima prompt</button><button type="submit" class="primary" id="run-btn">Esegui</button></div>
    </form>
    <pre id="run-result" class="result" hidden></pre>
  </div>

  <h3>Storico attività</h3>
  <ul id="activity" class="checks"></ul>
</section>
