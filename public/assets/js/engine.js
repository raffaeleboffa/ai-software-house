(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var browserOn = false;

  function cell(tr, text) { var td = document.createElement('td'); td.textContent = text; tr.appendChild(td); return td; }
  function warn(msg) { var w = $('eng-warn'); w.textContent = msg || ''; w.hidden = !msg; }

  function render(s) {
    var t = s.tasks || {};
    $('eng-status').textContent = 'Worker attivi: ' + s.alive_workers + ' · task pronti: ' + (t.READY || 0) + ' · in esecuzione: ' + (t.RUNNING || 0) +
      ' · in attesa di dipendenze: ' + (t.PENDING || 0) + ' · bloccati/falliti: ' + ((t.BLOCKED || 0) + (t.FAILED || 0));
    $('eng-auto').textContent = s.desired_workers > 0
      ? 'Riavvio automatico attivo: l\'app mantiene ' + s.desired_workers + (s.desired_workers === 1 ? ' worker' : ' worker') + ' finché ci sono task da eseguire.' + (s.restarted && s.restarted.length ? ' Appena riavviato: ' + s.restarted.join(', ') + '.' : '')
      : 'Riavvio automatico disattivato: se un worker si ferma resta fermo finché non lo riavvii.';
    var sel = $('eng-desired'); if (document.activeElement !== sel) { sel.value = String(s.desired_workers); }
    if ((t.READY || 0) > 0 && s.alive_workers === 0 && !browserOn) {
      warn('Ci sono task pronti ma nessun worker attivo: avvia un worker in background oppure attiva "Esegui dal browser".');
    } else if ($('eng-warn').dataset.sticky !== '1') { warn(''); }

    var tb = $('eng-workers').tBodies[0]; tb.textContent = '';
    if (!s.workers.length) { var tr0 = document.createElement('tr'); var td0 = document.createElement('td'); td0.colSpan = 6; td0.textContent = 'Nessun worker registrato.'; tr0.appendChild(td0); tb.appendChild(tr0); }
    s.workers.forEach(function (w) {
      var alive = Number(w.alive) === 1;
      var tr = document.createElement('tr');
      cell(tr, w.name);
      cell(tr, alive ? w.status : (w.status === 'STOPPED' ? 'FERMATO' : 'NON RISPONDE'));
      // Numero del task nel suo progetto (non l'id interno), con il nome del progetto.
      cell(tr, w.task_number ? '#' + w.task_number + (w.project_name ? ' · ' + w.project_name : '') : '-');
      cell(tr, String(w.tasks_done));
      cell(tr, w.heartbeat_age_s + ' s fa' + (w.last_error ? ' · ' + w.last_error : ''));
      var td = document.createElement('td');
      if (!alive) {
        var b = document.createElement('button'); b.type = 'button'; b.className = 'secondary'; b.textContent = 'Rimuovi';
        b.setAttribute('aria-label', 'Rimuovi ' + w.name + ' dall\'elenco');
        b.onclick = function () {
          A.api('/api/engine/workers/' + encodeURIComponent(w.name), { method: 'DELETE' }).then(refresh).catch(function (e) { warn(e.message); });
        };
        td.appendChild(b);
      }
      tr.appendChild(td); tb.appendChild(tr);
    });
    if (A.engine.onStatus) { A.engine.onStatus(s); }
  }

  function refresh() { return A.api('/api/engine/status').then(render).catch(function () {}); }

  $('eng-start').addEventListener('click', function () {
    var b = this; b.disabled = true; b.textContent = 'Avvio in corso…'; $('eng-warn').dataset.sticky = '';
    A.api('/api/engine/workers/start', { method: 'POST', body: { count: Number($('eng-count').value) } }).then(function (r) {
      if (r.errors.length) { $('eng-warn').dataset.sticky = '1'; warn(r.errors.join('\n')); }
      return refresh();
    }).catch(function (e) { $('eng-warn').dataset.sticky = '1'; warn(e.message); })
      .then(function () { b.disabled = false; b.textContent = 'Avvia worker in background'; });
  });
  $('eng-stop').addEventListener('click', function () { A.api('/api/engine/workers/stop', { method: 'POST', body: {} }).then(refresh); });
  $('eng-desired').addEventListener('change', function () {
    A.api('/api/engine/settings', { method: 'PUT', body: { desired_workers: Number(this.value) } }).then(refresh).catch(function (e) { warn(e.message); });
  });
  $('eng-cleanup').addEventListener('click', function () {
    A.api('/api/engine/workers/cleanup', { method: 'POST', body: {} }).then(refresh).catch(function (e) { warn(e.message); });
  });

  function loop() {
    if (!browserOn) { return; }
    A.api('/api/engine/tick', { method: 'POST', body: {} }).then(function (r) { setTimeout(loop, r.worked ? 300 : 3000); })
      .catch(function (e) { $('eng-warn').dataset.sticky = '1'; warn('Motore nel browser: ' + e.message); setTimeout(loop, 8000); });
  }
  $('eng-browser').addEventListener('change', function () { browserOn = this.checked; if (browserOn) { $('eng-warn').dataset.sticky = ''; loop(); } refresh(); });

  A.engine = { refresh: refresh };
  refresh();
  setInterval(refresh, 4000);
})();
