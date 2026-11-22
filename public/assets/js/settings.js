(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function fail(e) {
    if (e.status === 401) { location.replace(A.base + '/'); return; }
    var b = $('page-error'); b.textContent = e.message + (e.ref ? '\nRiferimento log: ' + e.ref : ''); b.hidden = false;
  }
  function row(dl, label, value, ok) { dl.appendChild(el('dt', label)); dl.appendChild(el('dd', value, ok === true ? 'yes' : (ok === false ? 'no' : ''))); }

  // ---------- Password ----------
  $('pw-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var m = $('pw-msg'); m.hidden = true; m.className = 'hint wide';
    A.api('/api/auth/password', { method: 'POST', body: A.formData(ev.target) }).then(function () {
      ev.target.reset(); m.textContent = 'Password modificata.'; m.hidden = false;
    }).catch(function (e) {
      var t = e.message; Object.keys(e.details || {}).forEach(function (k) { if (typeof e.details[k] === 'string') { t += ' ' + e.details[k]; } });
      m.textContent = t; m.className = 'error wide'; m.hidden = false;
    });
  });

  // ---------- Ambiente ----------
  function loadEnv() {
    return A.api('/api/system/info').then(function (i) {
      var dl = $('env'); dl.textContent = '';
      var hints = [];
      row(dl, 'Versione app', i.version);
      row(dl, 'PHP', i.php + ' (' + i.php_sapi + ', ' + i.os + ')', parseFloat(i.php) >= 8.2);
      row(dl, 'Database', (i.database.version || 'non raggiungibile') + ' · ' + i.database.name + ' @ ' + i.database.host, !!i.database.version);
      row(dl, 'Aggiornamenti database in attesa', i.pending_migrations === null ? 'n/d' : String(i.pending_migrations), i.pending_migrations === 0);
      Object.keys(i.extensions).forEach(function (k) { row(dl, 'Estensione ' + k, i.extensions[k] ? 'attiva' : 'MANCANTE', i.extensions[k]); });
      row(dl, 'Chiave di cifratura (APP_KEY)', i.app_key_set ? 'presente' : 'non ancora creata (si crea al primo salvataggio di una API key)', i.app_key_set ? true : null);
      row(dl, 'php.exe per i worker', i.php_cli || 'non trovato', !!i.php_cli);
      row(dl, 'Certificati SSL (CA bundle)', i.ca_bundle || 'non trovato (si usa quello di sistema)', i.ca_bundle ? true : null);
      row(dl, 'File .env scrivibile', i.writable.env ? 'sì' : 'no', i.writable.env);
      row(dl, 'Cartella storage scrivibile', i.writable.storage ? 'sì' : 'no', i.writable.storage);
      row(dl, 'Streaming delle risposte AI', i.ai.stream ? 'attivo (timeout = tempo senza dati)' : 'disattivo (timeout = durata totale)');
      row(dl, 'Ora del server (UTC)', i.server_time_utc);
      if (!i.php_cli) { hints.push('php.exe non trovato: imposta PHP_CLI_PATH nel file .env (es. C:\\xampp\\php\\php.exe) oppure usa "Esegui dal browser".'); }
      if (!i.extensions.openssl) { hints.push('Abilita extension=openssl in php.ini e riavvia Apache.'); }
      $('env-hints').textContent = hints.join(' ');
    });
  }

  // ---------- Log ----------
  function loadLogs() {
    $('x-logs').href = A.base + '/api/export/logs?format=csv&level=' + $('log-level').value; $('x-logs-json').href = A.base + '/api/export/logs?format=json&level=' + $('log-level').value;
    return A.api('/api/system/logs?level=' + $('log-level').value).then(function (d) {
      var tb = $('logs').tBodies[0]; tb.textContent = '';
      $('log-detail').hidden = true;
      if (!d.logs.length) { var r0 = document.createElement('tr'); var c0 = el('td', 'Nessuna voce.'); c0.colSpan = 5; r0.appendChild(c0); tb.appendChild(r0); }
      d.logs.forEach(function (l) {
        var tr = document.createElement('tr');
        tr.appendChild(el('td', l.created_at.slice(0, 19).replace('T', ' ')));
        var tdL = document.createElement('td'); tdL.appendChild(el('span', l.level, 'badge ' + (l.level === 'error' || l.level === 'critical' ? 'failed' : (l.level === 'warning' ? 'review' : 'idle')))); tr.appendChild(tdL);
        tr.appendChild(el('td', l.category + ' · ' + l.component));
        tr.appendChild(el('td', l.message.length > 160 ? l.message.slice(0, 160) + '…' : l.message, 'mid'));
        var tdB = document.createElement('td'); var b = el('button', l.ref, 'secondary mono'); b.type = 'button';
        b.onclick = function () {
          A.api('/api/system/logs/' + l.id).then(function (r) {
            var x = r.log; var out = $('log-detail');
            out.textContent = [x.created_at + ' UTC · ' + x.level + ' · ' + x.category + ' · ' + x.component, x.message, '', x.context ? 'Contesto: ' + x.context : '', x.exception_class ? 'Eccezione: ' + x.exception_class : '', x.stack_trace || ''].filter(Boolean).join('\n');
            out.hidden = false; out.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          }).catch(fail);
        };
        tdB.appendChild(b); tr.appendChild(tdB); tb.appendChild(tr);
      });
    });
  }
  $('log-refresh').addEventListener('click', function () { loadLogs().catch(fail); });
  $('log-level').addEventListener('change', function () { loadLogs().catch(fail); });

  // ---------- Avvisi e suoni ----------
  function loadNotif() {
    return A.api('/api/notifications/settings').then(function (d) {
      var f = $('nt-form').elements, s = d.settings;
      f.sound.checked = s.sound; f.desktop.checked = s.desktop; f.pc_sound.checked = s.pc_sound; f.volume.value = s.volume; f.repeat_minutes.value = s.repeat_minutes;
      if (!d.pc_sound_supported) { f.pc_sound.disabled = true; $('nt-test-pc').disabled = true; }
    });
  }
  function ntMsg(text, bad) { var m = $('nt-msg'); m.textContent = text; m.className = (bad ? 'error' : 'hint') + ' wide'; m.hidden = !text; }
  $('nt-form').addEventListener('submit', function (ev) {
    ev.preventDefault(); ntMsg('');
    var f = ev.target.elements;
    A.api('/api/notifications/settings', { method: 'PUT', body: { sound: f.sound.checked, desktop: f.desktop.checked, pc_sound: f.pc_sound.checked, volume: Number(f.volume.value), repeat_minutes: Number(f.repeat_minutes.value) } })
      .then(function () { ntMsg('Salvato.'); if (A.notify) { A.notify.refresh(); } }).catch(function (e) { ntMsg(e.message, true); });
  });
  $('nt-test-browser').addEventListener('click', function () {
    A.notify.testSound('attention').then(function (ok) { ntMsg(ok ? 'Se hai sentito il suono, il browser è a posto.' : 'Il browser non ha potuto suonare: clicca sulla pagina e riprova.', !ok); });
  });
  $('nt-test-problem').addEventListener('click', function () { A.notify.testSound('problem'); });
  $('nt-test-pc').addEventListener('click', function () {
    A.api('/api/notifications/test-pc', { method: 'POST', body: {} }).then(function () { ntMsg('Comando inviato: dovresti sentire due beep dal PC.'); }).catch(function (e) { ntMsg(e.message, true); });
  });
  $('nt-desktop').addEventListener('click', function () {
    A.notify.requestDesktop().then(function (r) { ntMsg(r === 'granted' ? 'Notifiche del desktop attive.' : (r === 'unsupported' ? 'Il browser non supporta le notifiche.' : 'Permesso non concesso: abilitalo dalle impostazioni del sito nel browser.'), r !== 'granted'); });
  });

  A.api('/api/auth/me').then(function (r) {
    if (r.user.role === 'admin') { $('notif-block').hidden = false; loadNotif().catch(fail); }
    if (r.user.role !== 'admin') { return null; }
    $('admin-only').hidden = false;
    return Promise.all([loadEnv(), loadLogs()]);
  }).catch(fail);
})();
