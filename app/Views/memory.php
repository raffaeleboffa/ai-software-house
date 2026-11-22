<header class="masthead">
  <h1>Memoria</h1>
  <p class="lead">Tre livelli: individuale (per agente), di progetto e aziendale. Agli agenti viene inviato solo ciò che è pertinente alla richiesta, non tutta la memoria.</p>
</header>

<p id="page-error" class="error" role="alert" hidden></p>

<section class="block" aria-labelledby="mem-list-title">
  <h2 id="mem-list-title">Voci</h2>
  <form id="filter-form" class="row" novalidate>
    <select name="scope" id="f-scope" aria-label="Ambito"><option value="">Tutti gli ambiti</option><option value="company">Aziendale</option><option value="agent">Agente</option><option value="project">Progetto</option></select>
    <select name="scope_id" id="f-agent" aria-label="Agente" hidden></select>
    <input name="q" type="search" placeholder="Cerca nel testo" aria-label="Cerca">
    <button type="submit" class="secondary">Filtra</button>
  </form>
  <p id="mem-info" class="hint"></p>
  <p><a class="btn secondary" id="x-memory" href="#">Esporta la memoria (JSON)</a></p>
  <div class="tablewrap"><table id="mem"><thead><tr><th>Ambito</th><th>Tipo</th><th>Titolo</th><th>Imp.</th><th>Usi</th><th></th></tr></thead><tbody></tbody></table></div>
</section>

<section class="block" aria-labelledby="mem-form-title">
  <h2 id="mem-form-title">Nuova voce</h2>
  <form id="mem-form" class="grid" novalidate>
    <label>Ambito<select name="scope" id="m-scope"><option value="company">Aziendale (solo admin)</option><option value="agent">Agente</option><option value="project">Progetto</option></select></label>
    <label id="m-agent-wrap" hidden>Agente<select name="agent_id" id="m-agent"></select></label>
    <label id="m-project-wrap" hidden>ID progetto<input name="project_id" type="number" min="1"></label>
    <label>Tipo<select name="kind" id="m-kind"></select></label>
    <label>Importanza (5 = sempre inclusa)<input name="importance" type="number" min="1" max="5" value="3"></label>
    <label class="wide">Titolo<input name="title" maxlength="190" required></label>
    <label class="wide">Contenuto<textarea name="content" rows="5" maxlength="4000" required></textarea></label>
    <label class="wide">Tag (separati da virgola)<input name="tags"></label>
    <p id="mem-error" class="error wide" role="alert" hidden></p>
    <div class="wide row"><button type="submit" class="primary" id="mem-save">Salva</button><button type="button" id="mem-cancel" class="secondary" hidden>Annulla modifica</button></div>
  </form>
</section>

<section class="block" aria-labelledby="ret-title">
  <h2 id="ret-title">Test di recupero</h2>
  <p class="hint">Mostra quali voci verrebbero inviate a un agente per una certa richiesta, con il punteggio.</p>
  <form id="ret-form" class="grid" novalidate>
    <label>Agente<select name="agent_id" id="r-agent"></select></label>
    <label>ID progetto (facoltativo)<input name="project_id" type="number" min="1"></label>
    <label class="wide">Richiesta di esempio<input name="q" maxlength="500" required></label>
    <div class="wide"><button type="submit" class="primary">Simula recupero</button></div>
  </form>
  <pre id="ret-result" class="result" hidden></pre>
</section>
