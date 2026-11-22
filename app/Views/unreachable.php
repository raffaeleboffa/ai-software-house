<header class="masthead">
  <h1>Database non raggiungibile</h1>
  <p class="lead">L'app è installata ma non riesce a collegarsi al database. Di solito basta avviare MySQL dal pannello di XAMPP.</p>
</header>
<section class="block">
  <p class="error"><?= \App\Core\View::e($detail ?? '') ?></p>
  <p class="hint">1. Nel pannello di controllo di XAMPP controlla che <strong>MySQL</strong> sia avviato (verde).<br>2. Ricarica questa pagina.<br>3. Se hai cambiato password o nome del database, o hai sostituito la cartella perdendo il file <code>.env</code>, ricollega il database.</p>
  <div class="row">
    <a class="btn primary" href="<?= \App\Core\View::e($base) ?>/">Riprova</a>
    <a class="btn secondary" href="<?= \App\Core\View::e($base) ?>/setup">Cambia i dati del database</a>
  </div>
</section>
