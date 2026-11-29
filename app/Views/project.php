<header class="masthead">
  <h1 id="p-name">Progetto</h1>
  <p class="lead" id="p-meta"></p>
</header>
<p id="page-error" class="error" role="alert" hidden></p>

<nav class="quicknav" aria-label="Scorciatoie della pagina">
  <a href="#chat-title">💬 Chat con il PM</a>
  <a href="#prop-title">📋 Proposte</a>
  <a href="#tasks-title">🗂️ Task</a>
  <a href="#comm-title">🔔 Comunicazioni</a>
  <a href="#ev-title">🕒 Attività</a>
</nav>

<section class="block" aria-labelledby="state-title">
  <h2 id="state-title">Stato</h2>
  <div id="p-stats" class="stats"></div>
  <p id="p-plan" class="hint"></p>
  <div class="row" id="p-actions"></div>
</section>

<?= \App\Core\View::render('engine_panel') ?>

<section class="block" aria-labelledby="chat-title">
  <h2 id="chat-title">Conversazione con il Project Manager</h2>
  <p class="hint">Il PM risponde alle tue domande ma non modifica il piano da qui. Le tue note vengono passate agli agenti nei task successivi.</p>
  <ul id="chat" class="checks"></ul>
  <form id="chat-form" class="row" novalidate>
    <input name="message" id="chat-input" maxlength="5000" placeholder="Scrivi al Project Manager" aria-label="Messaggio" class="grow">
    <button type="submit" class="primary flat" id="chat-btn">Invia</button>
    <button type="button" class="secondary" id="change-btn">Chiedi modifiche al PM</button>
  </form>
</section>

<section class="block" aria-labelledby="prop-title">
  <h2 id="prop-title">Proposte del Project Manager</h2>
  <p class="hint">Descrivi nella chat cosa non va o cosa vuoi migliorare e premi «Chiedi modifiche al PM»: propone i task necessari, anche a progetto concluso. Nessun task parte finché non approvi la proposta.</p>
  <div id="proposals"></div>
</section>

<section class="block" aria-labelledby="tasks-title">
  <h2 id="tasks-title">Task</h2>
  <div class="row mb">
    <button type="button" id="task-filter-toggle" class="secondary small">Mostra anche completati e annullati</button>
    <span id="task-filter-info" class="hint"></span>
  </div>
  <div class="tablewrap"><table id="tasks"><thead><tr><th>#</th><th>Task</th><th>Agente</th><th>Stato</th><th>Dipende da</th><th>Tent.</th><th></th></tr></thead><tbody></tbody></table></div>
  <details class="more"><summary>Aggiungi un task a mano (anche a progetto concluso: lo riapre)</summary>
    <form id="task-form" class="grid" novalidate>
      <label class="wide">Titolo<input name="title" maxlength="190" required></label>
      <label class="wide">Descrizione<textarea name="description" rows="4" required></textarea></label>
      <label>Agente<select name="agent_id" id="t-agent"></select></label>
      <label>Fase<select name="phase" id="t-phase"></select></label>
      <label>Priorità (1-6)<input name="priority" type="number" min="1" max="6" value="4"></label>
      <label>Dipende dai task (numeri separati da virgola)<input name="depends_on"></label>
      <p id="task-error" class="error wide" role="alert" hidden></p>
      <div class="wide"><button type="submit" class="primary">Aggiungi task</button></div>
    </form>
  </details>
</section>

<section id="task-detail" class="block" aria-labelledby="td-title" hidden>
  <h2 id="td-title">Dettaglio task</h2>
  <p id="td-meta" class="hint"></p>
  <p id="td-error" class="error" hidden></p>
  <div class="row" id="td-actions"></div>
  <details id="manual-plan" class="more" hidden><summary>Incolla un piano JSON a mano</summary>
    <textarea id="manual-plan-text" rows="8" class="mono" aria-label="Piano in formato JSON" placeholder='{"summary":"...","tasks":[...]}'></textarea>
    <div class="row"><button type="button" id="manual-plan-btn" class="primary flat small">Applica il piano</button></div>
  </details>
  <h3>Risultato</h3>
  <pre id="td-result" class="result"></pre>
  <h3>Tentativi e registro</h3>
  <ul id="td-log" class="checks"></ul>
</section>

<section class="block" aria-labelledby="comm-title">
  <h2 id="comm-title">Comunicazioni tra agenti</h2>
  <ul id="comms" class="checks"></ul>
</section>

<section class="block" aria-labelledby="ev-title">
  <h2 id="ev-title">Attività del progetto</h2>
  <ul id="events" class="checks"></ul>
</section>