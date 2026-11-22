<header class="masthead">
  <h1>Workspace</h1>
  <p class="lead">I file reali dei progetti. Ogni modifica è una versione con autore e task: puoi vedere la cronologia, confrontare e ripristinare. Il codice dei file non viene mai eseguito.</p>
</header>
<p id="page-error" class="error" role="alert" hidden></p>

<div class="row mb">
  <label class="inline">Progetto <select id="project-select" aria-label="Progetto"></select></label>
  <a class="btn secondary" id="x-zip" href="#" hidden>Scarica tutto (ZIP)</a>
  <span id="ws-summary" class="hint"></span>
</div>

<div class="ws">
  <aside class="ws-side" aria-label="File del progetto">
    <form id="search-form" class="row" novalidate>
      <input id="search-q" type="search" placeholder="Cerca nei file" aria-label="Cerca nei file" class="grow">
      <button type="submit" class="secondary small">Cerca</button>
    </form>
    <ul id="search-results" class="search-results" hidden></ul>
    <div id="tree" class="tree" aria-live="polite"></div>
    <details class="more"><summary>Nuovo file</summary>
      <form id="new-form" class="grid" novalidate>
        <label class="wide">Percorso<input name="path" placeholder="docs/note.md" autocomplete="off" required></label>
        <label class="wide">Contenuto<textarea name="content" rows="5" class="mono"></textarea></label>
        <p id="new-error" class="error wide" role="alert" hidden></p>
        <div class="wide"><button type="submit" class="primary flat small">Crea file</button></div>
      </form>
    </details>
  </aside>

  <section class="ws-main" aria-live="polite">
    <p id="ws-empty" class="hint">Seleziona un file dall'elenco.</p>
    <div id="viewer" hidden>
      <div class="ws-head">
        <h2 id="v-path" class="mono"></h2>
        <p id="v-meta" class="hint"></p>
        <p id="v-warn" class="error" hidden></p>
        <div class="row" id="v-actions"></div>
      </div>
      <ol id="code" class="code" tabindex="0" aria-label="Contenuto del file"></ol>
      <form id="edit-form" hidden novalidate>
        <textarea id="edit-text" rows="22" class="mono" aria-label="Modifica il contenuto" spellcheck="false"></textarea>
        <div class="row"><input id="edit-msg" placeholder="Nota sulla modifica (facoltativa)" class="grow" maxlength="200"><button type="submit" class="primary flat">Salva nuova versione</button><button type="button" id="edit-cancel" class="secondary">Annulla</button></div>
        <p id="edit-error" class="error" role="alert" hidden></p>
      </form>
      <div id="hist-wrap" hidden>
        <h3>Cronologia</h3>
        <div class="tablewrap"><table id="hist"><thead><tr><th>Versione</th><th>Operazione</th><th>Autore</th><th>Task</th><th>Quando (UTC)</th><th>Note</th><th></th></tr></thead><tbody></tbody></table></div>
      </div>
      <div id="diff-wrap" hidden>
        <h3 id="diff-title">Differenze</h3>
        <pre id="diff" class="diff"></pre>
      </div>
    </div>
  </section>
</div>

<section class="block" aria-labelledby="ops-title">
  <h2 id="ops-title">Operazioni sui file</h2>
  <p class="hint">Include anche quelle <strong>rifiutate</strong> (errore di sintassi, patch ambigua, permesso mancante…) con il motivo: serve a capire perché un agente non è riuscito a scrivere.</p>
  <div class="tablewrap"><table id="ops"><thead><tr><th>Quando (UTC)</th><th>Esito</th><th>Operazione</th><th>File</th><th>Autore</th><th>Task</th><th>Dettaglio</th></tr></thead><tbody></tbody></table></div>
</section>
