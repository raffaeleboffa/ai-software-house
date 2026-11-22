<header class="masthead">
  <h1>Progetti</h1>
  <p class="lead">Descrivi cosa vuoi realizzare: gli agenti analizzano, progettano, pianificano e poi eseguono, con la tua approvazione del piano.</p>
</header>
<p id="page-error" class="error" role="alert" hidden></p>

<?= \App\Core\View::render('engine_panel') ?>

<section class="block" aria-labelledby="new-title">
  <h2 id="new-title">Nuovo progetto</h2>
  <form id="project-form" class="grid" novalidate>
    <label class="wide">Nome<input name="name" maxlength="120" required></label>
    <label class="wide">Cosa vuoi realizzare<textarea name="brief" rows="6" maxlength="20000" required placeholder="Es. Una piattaforma per gestire prenotazioni e ordini di un ristorante, con area per i clienti e pannello per il personale."></textarea></label>
    <p id="project-error" class="error wide" role="alert" hidden></p>
    <div class="wide"><button type="submit" class="primary" id="project-btn">Crea progetto e avvia l'analisi</button></div>
  </form>
</section>

<section class="block" aria-labelledby="list-title">
  <h2 id="list-title">Elenco</h2>
  <div class="tablewrap"><table id="projects"><thead><tr><th>Progetto</th><th>Stato</th><th>Fase</th><th>Avanzamento</th><th>Attenzione</th><th></th></tr></thead><tbody></tbody></table></div>
</section>

<section class="block" aria-labelledby="ev-title">
  <h2 id="ev-title">Attività in tempo reale</h2>
  <ul id="events" class="checks" aria-live="polite"></ul>
</section>
