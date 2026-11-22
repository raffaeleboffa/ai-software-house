(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var baseTitle = document.title;
  var LS = 'aish_notif_last';

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }

  // ---------------------------------------------------------------- stato del motore
  function pill(text, on) {
    $('engine-text').textContent = text;
    $('engine-pill').className = 'pill ' + (on ? 'on' : 'off');
  }
  function engine() {
    A.api('/api/engine/status').then(function (s) {
      var ready = (s.tasks && s.tasks.READY) || 0;
      if (s.alive_workers > 0) { pill('Motore: ' + s.alive_workers + (s.alive_workers === 1 ? ' worker attivo' : ' worker attivi'), true); }
      else if (ready > 0) { pill('Motore fermo: ' + ready + ' task in attesa', false); }
      else { pill('Motore: nessun worker attivo', false); }
    }).catch(function () { pill('Motore: stato non disponibile', false); });
  }

  // ---------------------------------------------------------------- aggiornamenti database
  function updates() {
    A.api('/api/health').then(function (h) {
      var n = Number((h.details || {}).pending_migrations || 0);
      if (n > 0) {
        $('update-banner').hidden = false;
        $('update-text').textContent = 'Ci sono ' + n + ' aggiornamenti del database da applicare: finché non li applichi alcune pagine possono dare errore.';
        if (A.user && A.user.role === 'admin') { $('update-btn').hidden = false; }
      }
    }).catch(function () {});
  }
  $('update-btn').addEventListener('click', function () {
    var b = this; b.disabled = true; b.textContent = 'Aggiornamento…';
    A.api('/api/system/migrate', { method: 'POST', body: {} }).then(function () { location.reload(); }).catch(function (e) {
      $('update-text').textContent = 'Aggiornamento non riuscito: ' + e.message; b.disabled = false; b.textContent = 'Applica aggiornamenti';
    });
  });
  $('logout-btn').addEventListener('click', function () {
    A.api('/api/auth/logout', { method: 'POST', body: {} }).then(function () { location.replace(A.base + '/'); }).catch(function () { location.replace(A.base + '/'); });
  });

  // ---------------------------------------------------------------- avvisi: suono, notifica del desktop, riquadro
  var N = { last: null, settings: { sound: true, desktop: true, volume: 0.6, repeat_minutes: 3 }, ctx: null, lastSound: 0, unread: [] };

  function audioCtx() {
    if (!N.ctx) { var C = window.AudioContext || window.webkitAudioContext; if (!C) { return null; } N.ctx = new C(); }
    return N.ctx;
  }
  function audioOk() { return !!N.ctx && N.ctx.state === 'running'; }
  function unlockAudio() {
    var c = audioCtx();
    if (c && c.state === 'suspended') { c.resume().then(refreshHint); }
    refreshHint();
  }
  // I browser permettono l'audio solo dopo un'interazione: il primo clic/tasto sblocca i suoni.
  ['click', 'keydown', 'touchstart'].forEach(function (ev) { document.addEventListener(ev, unlockAudio, { passive: true }); });

  // [frequenza Hz, durata s, pausa s]
  var PATTERN = {
    attention: [[880, 0.18, 0.06], [1175, 0.3, 0.0]],
    problem: [[440, 0.22, 0.08], [440, 0.22, 0.08], [330, 0.5, 0.0]]
  };
  function playPattern(kind) {
    var c = audioCtx();
    if (!c || c.state !== 'running') { return false; }
    var t = c.currentTime + 0.02, vol = Math.max(0.05, Math.min(1, Number(N.settings.volume) || 0.6));
    (PATTERN[kind] || PATTERN.attention).forEach(function (b) {
      var o = c.createOscillator(), g = c.createGain();
      o.type = kind === 'problem' ? 'sawtooth' : 'sine'; o.frequency.value = b[0];
      g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(vol * 0.5, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + b[1]);
      o.connect(g); g.connect(c.destination); o.start(t); o.stop(t + b[1] + 0.02);
      t += b[1] + b[2];
    });
    N.lastSound = Date.now();
    return true;
  }
  function refreshHint() { $('audio-hint').hidden = !(N.settings.sound && !audioOk()); }
  $('audio-hint').addEventListener('click', function () { unlockAudio(); setTimeout(function () { playPattern('attention'); }, 150); });

  function linkFor(n) { return n.project_id ? A.base + '/projects/' + n.project_id : A.base + '/dashboard'; }

  function toast(n) {
    var t = el('div', null, 'toast ' + n.severity);
    t.appendChild(el('strong', n.title)); t.appendChild(el('span', n.message));
    var a = el('a', ' Apri', 'linkbtn'); a.href = linkFor(n); t.appendChild(a);
    $('toasts').appendChild(t);
    setTimeout(function () { if (t.parentNode) { t.parentNode.removeChild(t); } }, n.severity === 'problem' ? 20000 : 10000);
  }
  function desktop(n) {
    if (!N.settings.desktop || !('Notification' in window) || Notification.permission !== 'granted') { return; }
    try {
      var x = new Notification(n.title, { body: n.message, tag: 'aish-' + n.id, requireInteraction: true });
      x.onclick = function () { window.focus(); location.href = linkFor(n); x.close(); };
    } catch (e) { /* alcuni browser richiedono un service worker: l'avviso resta comunque nel riquadro */ }
  }
  function alertFor(n) {
    toast(n);
    if (n.severity === 'info') { return; }
    if (N.settings.sound) { playPattern(n.severity === 'problem' ? 'problem' : 'attention'); }
    desktop(n);
  }

  function renderPanel(list, urgent) {
    N.unread = list;
    var ul = $('notif-list'); ul.textContent = '';
    if (!list.length) { ul.appendChild(el('li', 'Nessun avviso non letto.', 'info')); }
    list.forEach(function (n) {
      var li = el('li', null, n.severity);
      li.appendChild(el('strong', n.title)); li.appendChild(el('span', n.message)); li.appendChild(el('small', n.created_at.slice(0, 19).replace('T', ' ') + ' UTC'));
      var row = el('div', null, 'row');
      var a = el('a', 'Apri', 'linkbtn'); a.href = linkFor(n); row.appendChild(a);
      var b = el('button', 'Letto', 'ghost small'); b.type = 'button';
      b.onclick = function () { A.api('/api/notifications/read', { method: 'POST', body: { ids: [Number(n.id)] } }).then(pollNotifications); };
      row.appendChild(b); li.appendChild(row); ul.appendChild(li);
    });
    var c = $('bell-count'); c.hidden = list.length === 0; c.textContent = urgent > 9 ? '9+' : String(list.length > 9 ? '9+' : list.length);
    c.className = 'count' + (urgent === 0 ? ' calm' : '');
    document.title = (urgent > 0 ? '(' + urgent + ') ' : '') + baseTitle;
    $('notif-desktop-hint').hidden = !(N.settings.desktop && 'Notification' in window && Notification.permission === 'default');
  }

  function pollNotifications() {
    var stored = localStorage.getItem(LS);
    // Il cursore e' condiviso tra le schede: l'avviso suona una volta sola anche con piu' pagine aperte.
    var after = Math.max(N.last === null ? 0 : N.last, stored !== null ? Number(stored) : 0);
    return A.api('/api/notifications?after=' + after + '&audio=' + (N.settings.sound && audioOk() ? 1 : 0)).then(function (d) {
      N.settings = d.settings;
      var first = N.last === null && stored === null; // primo accesso in assoluto: non riprodurre il passato
      if (!first) { d.notifications.forEach(alertFor); }
      N.last = d.last_id;
      try { localStorage.setItem(LS, String(d.last_id)); } catch (e) { /* storage non disponibile */ }
      renderPanel(d.unread, d.urgent_count);
      refreshHint();
      // Promemoria nel browser finché ci sono avvisi urgenti non letti.
      var every = Number(N.settings.repeat_minutes) * 60000;
      if (N.settings.sound && every > 0 && d.urgent_count > 0 && Date.now() - N.lastSound > every) {
        playPattern(d.unread.some(function (n) { return n.severity === 'problem'; }) ? 'problem' : 'attention');
      }
    }).catch(function () {});
  }

  $('bell').addEventListener('click', function () {
    var p = $('notif-panel'); p.hidden = !p.hidden; this.setAttribute('aria-expanded', String(!p.hidden));
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('notif-panel').hidden) { $('notif-panel').hidden = true; $('bell').setAttribute('aria-expanded', 'false'); $('bell').focus(); } });
  $('notif-readall').addEventListener('click', function () { A.api('/api/notifications/read', { method: 'POST', body: { all: true } }).then(pollNotifications); });
  function requestDesktop() {
    if (!('Notification' in window)) { return Promise.resolve('unsupported'); }
    return Promise.resolve(Notification.requestPermission()).then(function (r) { pollNotifications(); return r; });
  }
  $('notif-enable-desktop').addEventListener('click', requestDesktop);

  // Funzioni usate dalla pagina Impostazioni.
  A.notify = {
    testSound: function (kind) { unlockAudio(); return new Promise(function (res) { setTimeout(function () { res(playPattern(kind || 'attention')); }, 150); }); },
    requestDesktop: requestDesktop,
    desktopPermission: function () { return 'Notification' in window ? Notification.permission : 'unsupported'; },
    refresh: pollNotifications
  };

  A.api('/api/auth/me').then(function (r) {
    A.user = r.user;
    $('who-name').textContent = r.user.username + ' · ' + r.user.role;
    updates();
    engine();
    pollNotifications();
    setInterval(engine, 6000);
    setInterval(pollNotifications, 4000);
  }).catch(function (e) { if (e.status === 401) { location.replace(A.base + '/'); } });
})();
