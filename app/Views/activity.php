<header class="masthead">
  <h1>Attività</h1>
  <p class="lead">Registro in tempo reale di ciò che succede e di cosa si dicono gli agenti. Le conversazioni con te e le comunicazioni interne sono tenute separate.</p>
</header>
<p id="page-error" class="error" role="alert" hidden></p>

<form id="filters" class="row mb" novalidate>
  <label class="inline">Progetto <select id="f-project"><option value="">Tutti</option></select></label>
  <label class="inline">Comunicazioni <select id="f-vis"><option value="internal">Tra agenti e sistema</option><option value="user">Con te</option><option value="all">Tutte</option></select></label>
</form>
<p class="row mb" id="exports"><span class="hint">Esporta (rispetta i filtri):</span>
  <a class="btn secondary" id="x-events" href="#">Eventi CSV</a> <a class="btn secondary" id="x-events-json" href="#">Eventi JSON</a>
  <a class="btn secondary" id="x-comms" href="#">Comunicazioni CSV</a> <a class="btn secondary" id="x-comms-json" href="#">Comunicazioni JSON</a></p>

<div class="cols">
  <section class="block" aria-labelledby="ev-title">
    <h2 id="ev-title">Eventi</h2>
    <ul id="events" class="checks" aria-live="polite"></ul>
  </section>
  <section class="block" aria-labelledby="co-title">
    <h2 id="co-title">Comunicazioni</h2>
    <ul id="comms" class="checks"></ul>
  </section>
</div>
