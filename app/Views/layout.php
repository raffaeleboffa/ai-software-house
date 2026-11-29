<?php
/** @var string $title @var string $content @var string $base @var string $script */
use App\Core\View;

$e = [View::class, 'e'];
$shell = !empty($shell);
$nav = isset($nav) ? (string) $nav : '';
$items = [
    ['dashboard', 'Panoramica', '/dashboard'], ['projects', 'Progetti', '/projects'], ['workspace', 'Workspace', '/files'], ['agents', 'Agenti', '/agents'],
    ['memory', 'Memoria', '/memory'], ['activity', 'Attività', '/activity'], ['providers', 'Provider AI', '/providers'], ['settings', 'Impostazioni', '/settings'],
    ['help', 'Guida', '/help'],
];
?>
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="app-base" content="<?= $e($base) ?>">
<meta name="robots" content="noindex">
<title><?= $e($title) ?> · AI Software House</title>
<link rel="stylesheet" href="<?= $e($base) ?>/assets/css/app.css">
</head>
<body class="<?= $shell ? 'has-shell' : 'plain' ?>">
<?php if ($shell): ?>
<a class="skip" href="#content">Vai al contenuto</a>
<div class="app">
  <aside class="side" aria-label="Navigazione principale">
    <a class="brand" href="<?= $e($base) ?>/dashboard"><span class="mark" aria-hidden="true">{ }</span><span>AI Software House</span></a>
    <nav>
      <ul class="navlist">
<?php foreach ($items as [$key, $label, $path]): ?>
        <li><a class="navlink<?= $key === $nav ? ' is-current' : '' ?>" href="<?= $e($base . $path) ?>"<?= $key === $nav ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a></li>
<?php endforeach; ?>
      </ul>
    </nav>
    <p class="side-foot">Versione <?= $e(\App\Core\Config::get('app.version')) ?></p>
  </aside>
  <div class="main">
    <header class="topbar">
      <span id="engine-pill" class="pill" title="Worker che eseguono i task"><span class="dot" aria-hidden="true"></span><span id="engine-text">Motore: controllo…</span></span>
      <span class="alerts">
        <button type="button" id="audio-hint" class="ghost small" hidden>Attiva i suoni</button>
        <button type="button" id="bell" class="ghost small" aria-expanded="false" aria-controls="notif-panel">Avvisi <span id="bell-count" class="count" hidden>0</span></button>
      </span>
      <span class="who"><span id="who-name"></span><button type="button" id="logout-btn" class="ghost">Esci</button></span>
    </header>
    <section id="notif-panel" class="notif-panel" aria-label="Avvisi non letti" hidden>
      <div class="notif-head"><strong>Avvisi non letti</strong><button type="button" id="notif-readall" class="ghost small">Segna tutti come letti</button></div>
      <ul id="notif-list" class="notif-list"></ul>
      <p id="notif-desktop-hint" class="hint" hidden><button type="button" id="notif-enable-desktop" class="secondary small">Attiva le notifiche del desktop</button></p>
    </section>
    <div id="toasts" class="toasts" aria-live="assertive"></div>
    <div id="update-banner" class="banner" role="status" hidden>
      <span id="update-text"></span> <button type="button" id="update-btn" class="primary small" hidden>Applica aggiornamenti</button>
    </div>
    <main id="content" class="content">
<?= $content ?>
    </main>
  </div>
</div>
<?php else: ?>
<main class="shell">
<?= $content ?>
</main>
<?php endif; ?>
<script src="<?= $e($base) ?>/assets/js/common.js"></script>
<?php if ($shell): ?><script src="<?= $e($base) ?>/assets/js/shell.js"></script>
<?php endif; ?>
<?php if (!empty($extra)): ?><script src="<?= $e($base) ?>/assets/js/<?= $e($extra) ?>"></script>
<?php endif; ?>
<?php if (!empty($script)): ?><script src="<?= $e($base) ?>/assets/js/<?= $e($script) ?>"></script>
<?php endif; ?>
</body>
</html>