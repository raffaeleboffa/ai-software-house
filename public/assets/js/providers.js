(function () {
  'use strict';
  var A = window.AISH;
  var state = { provider: null, models: [] };
  var $ = function (id) { return document.getElementById(id); };

  function el(tag, text, cls) {
    var n = document.createElement(tag);
    if (text !== undefined && text !== null) { n.textContent = text; }
    if (cls) { n.className = cls; }
    return n;
  }
  function showError(id, msg) { var b = $(id); b.textContent = msg || ''; b.hidden = !msg; }
  function errText(e) {
    var lines = [e.message];
    Object.keys(e.details || {}).forEach(function (k) { if (typeof e.details[k] === 'string') { lines.push(k + ': ' + e.details[k]); } });
    if (e.ref) { lines.push('Riferimento log: ' + e.ref); }
    return lines.join('\n');
  }
  function fmt(n) { return n === null || n === undefined ? '-' : Number(n).toLocaleString('it-IT'); }

  $('x-ai').href = A.base + '/api/export/ai-requests?format=csv';

  // ---------- Dati principali ----------
  function load() {
    return A.api('/api/providers').then(function (d) {
      var p = d.providers[0];
      if (!p) { throw new Error('Nessun provider configurato.'); }
      state.provider = p.provider;
      state.models = p.models;
      renderCreds(p.credentials);
      renderLimits(p.provider);
      renderModels();
      renderTestSelect();
    });
  }

  // ---------- API key ----------
  function renderCreds(list) {
    var ul = $('creds');
    ul.textContent = '';
    if (!list.length) { ul.appendChild(el('li', 'Nessuna chiave inserita.', 'check pending')); return; }
    list.forEach(function (c) {
      var li = el('li', null, 'cred');
      var info = el('div');
      info.appendChild(el('strong', c.label + '  ' + c.key_hint));
      var s = [c.is_active ? 'Attiva' : 'Disattivata'];
      if (c.rpm_limit) { s.push('limite proprio ' + c.rpm_limit + ' RPM'); }
      if (c.blocked_until) { s.push('in pausa fino a ' + c.blocked_until + ' UTC' + (c.block_reason ? ' (' + c.block_reason + ')' : '')); }
      info.appendChild(el('small', s.join(' - ')));
      if (c.last_error) { info.appendChild(el('small', 'Ultimo errore: ' + c.last_error)); }
      var act = el('div', null, 'actions');
      var t = el('button', c.is_active ? 'Disattiva' : 'Attiva', 'secondary'); t.type = 'button';
      t.onclick = function () { A.api('/api/credentials/' + c.id, { method: 'PUT', body: { is_active: !c.is_active } }).then(load).catch(function (e) { showError('page-error', errText(e)); }); };
      act.appendChild(t);
      if (c.blocked_until) {
        var u = el('button', 'Sblocca', 'secondary'); u.type = 'button';
        u.onclick = function () { A.api('/api/credentials/' + c.id, { method: 'PUT', body: { clear_block: true } }).then(load).catch(function (e) { showError('page-error', errText(e)); }); };
        act.appendChild(u);
      }
      var d = el('button', 'Elimina', 'secondary'); d.type = 'button';
      d.onclick = function () {
        if (confirm('Eliminare la chiave "' + c.label + '"? L\'operazione non si puo\' annullare.')) {
          A.api('/api/credentials/' + c.id, { method: 'DELETE' }).then(load).catch(function (e) { showError('page-error', errText(e)); });
        }
      };
      act.appendChild(d);
      li.appendChild(info); li.appendChild(act); ul.appendChild(li);
    });
  }

  $('cred-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    showError('cred-error', '');
    var data = A.formData(ev.target);
    if (data.rpm_limit === '') { delete data.rpm_limit; }
    var btn = ev.target.querySelector('button[type="submit"]'); btn.disabled = true;
    A.api('/api/providers/' + state.provider.id + '/credentials', { method: 'POST', body: data }).then(function () {
      ev.target.reset(); return load();
    }).catch(function (e) { showError('cred-error', errText(e)); }).then(function () { btn.disabled = false; });
  });

  // ---------- Limiti ----------
  var limitFields = ['rpm_limit', 'safety_buffer', 'window_seconds', 'max_concurrency', 'retry_max', 'retry_base_delay_s', 'retry_max_delay_s', 'request_timeout_s'];
  function renderLimits(p) {
    var f = $('limits-form');
    limitFields.forEach(function (k) { f.elements[k].value = p[k]; });
    $('limits-info').textContent = 'Soglia operativa attuale: ' + p.operating_threshold + ' richieste ogni ' + p.window_seconds + ' secondi (limite meno buffer).';
  }
  $('limits-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    showError('limits-error', '');
    var body = {};
    limitFields.forEach(function (k) { body[k] = parseInt(ev.target.elements[k].value, 10); });
    A.api('/api/providers/' + state.provider.id, { method: 'PUT', body: body }).then(load).then(function () {
      $('limits-info').textContent += ' Salvato.';
    }).catch(function (e) { showError('limits-error', errText(e)); });
  });

  // ---------- Modelli ----------
  function renderModels() {
    var q = $('model-filter').value.trim().toLowerCase();
    var tb = $('models').tBodies[0];
    tb.textContent = '';
    var shown = 0;
    state.models.forEach(function (m) {
      if (q && m.model_id.toLowerCase().indexOf(q) === -1) { return; }
      if (shown >= 60) { return; }
      shown++;
      var tr = document.createElement('tr');
      var tdOn = document.createElement('td');
      var cb = document.createElement('input'); cb.type = 'checkbox'; cb.checked = Number(m.is_enabled) === 1;
      cb.setAttribute('aria-label', 'Attiva ' + m.model_id);
      cb.onchange = function () { save(m, { is_enabled: cb.checked }); };
      tdOn.appendChild(cb);
      var tdName = el('td', m.model_id, 'mid');
      var tdUse = document.createElement('td');
      var sel = document.createElement('select');
      ['general', 'code', 'reasoning', 'fast'].forEach(function (v) { var o = el('option', v); o.value = v; if (m.purpose === v) { o.selected = true; } sel.appendChild(o); });
      sel.setAttribute('aria-label', 'Uso di ' + m.model_id);
      sel.onchange = function () { save(m, { purpose: sel.value }); };
      tdUse.appendChild(sel);
      tr.appendChild(tdOn); tr.appendChild(tdName); tr.appendChild(tdUse);
      [['context_window', 'Contesto'], ['max_output_tokens', 'Output max'], ['rpm_limit', 'RPM']].forEach(function (f) {
        var td = document.createElement('td');
        var inp = document.createElement('input'); inp.type = 'number'; inp.min = '1';
        inp.value = m[f[0]] === null ? '' : m[f[0]];
        inp.setAttribute('aria-label', f[1] + ' di ' + m.model_id);
        inp.onchange = function () { var b = {}; b[f[0]] = inp.value === '' ? null : parseInt(inp.value, 10); save(m, b); };
        td.appendChild(inp); tr.appendChild(td);
      });
      tb.appendChild(tr);
    });
    var enabled = state.models.filter(function (m) { return Number(m.is_enabled) === 1; }).length;
    $('model-info').textContent = state.models.length
      ? state.models.length + ' modelli noti, ' + enabled + ' attivi. Mostrati al massimo 60: usa il filtro per cercare.'
      : 'Nessun modello: aggiungi una chiave e scarica l\'elenco.';
  }
  function save(m, body) {
    showError('page-error', '');
    A.api('/api/models/' + m.id, { method: 'PUT', body: body }).then(load).catch(function (e) { showError('page-error', errText(e)); load(); });
  }
  $('model-filter').addEventListener('input', renderModels);
  $('sync').addEventListener('click', function () {
    var b = $('sync'); b.disabled = true; b.textContent = 'Download in corso…'; showError('page-error', '');
    A.api('/api/providers/' + state.provider.id + '/models/sync', { method: 'POST', body: {} }).then(function (r) {
      return load().then(function () { $('model-info').textContent = r.found + ' modelli trovati, ' + r.new + ' nuovi. ' + $('model-info').textContent; });
    }).catch(function (e) { showError('page-error', errText(e)); }).then(function () { b.disabled = false; b.textContent = 'Scarica elenco modelli'; });
  });

  // ---------- Test ----------
  function renderTestSelect() {
    var s = $('test-model'); s.textContent = '';
    var en = state.models.filter(function (m) { return Number(m.is_enabled) === 1; });
    if (!en.length) { var o = el('option', 'Nessun modello attivo'); o.value = ''; s.appendChild(o); }
    en.forEach(function (m) { var o = el('option', m.model_id); o.value = m.id; s.appendChild(o); });
  }
  $('test-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var data = A.formData(ev.target);
    var body = { prompt: data.prompt };
    if (data.model_row_id) { body.model_row_id = parseInt(data.model_row_id, 10); }
    var btn = $('test-btn'); btn.disabled = true; btn.textContent = 'Richiesta in corso…';
    var out = $('test-result'); out.hidden = true;
    A.api('/api/providers/' + state.provider.id + '/test', { method: 'POST', body: body }).then(function (r) {
      var q = r.request;
      var lines = ['Richiesta #' + q.id + ' - ' + q.status + (q.completion_status ? ' (' + q.completion_status + ')' : ''),
        'Tentativi: ' + q.attempts + ' | attesa in coda: ' + q.wait_ms + ' ms | durata: ' + fmt(q.exec_ms) + ' ms',
        'Token: ' + fmt(q.input_tokens) + ' in / ' + fmt(q.output_tokens) + ' out'];
      if (q.error_code) { lines.push('Errore: ' + q.error_code + ' - ' + q.error_message); }
      if (q.text) { lines.push('', q.text); }
      out.textContent = lines.join('\n'); out.hidden = false;
      refreshMonitor();
    }).catch(function (e) { out.textContent = errText(e); out.hidden = false; })
      .then(function () { btn.disabled = false; btn.textContent = 'Invia richiesta di prova'; });
  });

  // ---------- Monitor ----------
  function stat(label, value, cls) {
    var d = el('div', null, 'stat' + (cls ? ' ' + cls : ''));
    d.appendChild(el('b', value)); d.appendChild(el('span', label)); return d;
  }
  function refreshMonitor() {
    return A.api('/api/ai/monitor').then(function (m) {
      var p = m.providers[0]; var box = $('monitor'); box.textContent = '';
      if (p) {
        var near = p.current_rpm >= p.limits.operating_threshold;
        box.appendChild(stat('RPM correnti / soglia', p.current_rpm + ' / ' + p.limits.operating_threshold, near ? 'warn' : ''));
        box.appendChild(stat('In corso (max ' + p.limits.max_concurrency + ')', String(p.in_flight)));
        box.appendChild(stat('In coda', String(p.queue.QUEUED || 0)));
        box.appendChild(stat('Errori 429 (24 h)', String(p.last_24h.http_429), p.last_24h.http_429 ? 'warn' : ''));
        box.appendChild(stat('Falliti (24 h)', String(p.last_24h.failed), p.last_24h.failed ? 'bad' : ''));
        box.appendChild(stat('Tempo medio', p.last_24h.avg_response_ms === null ? '-' : fmt(p.last_24h.avg_response_ms) + ' ms'));
        box.appendChild(stat('Token in / out (24 h)', fmt(p.last_24h.input_tokens) + ' / ' + fmt(p.last_24h.output_tokens)));
        box.appendChild(stat('Risposte troncate (24 h)', String(p.last_24h.truncated_responses)));
      }
      var tb = $('recent').tBodies[0]; tb.textContent = '';
      if (!m.recent_requests.length) {
        var tr0 = document.createElement('tr'); var td0 = el('td', 'Nessuna richiesta ancora.'); td0.colSpan = 7; tr0.appendChild(td0); tb.appendChild(tr0);
      }
      m.recent_requests.forEach(function (r) {
        var tr = document.createElement('tr');
        [r.id, r.status + (r.completion_status && r.completion_status !== 'COMPLETED' ? ' / ' + r.completion_status : ''), r.model_id || '-', r.attempts,
          fmt(r.input_tokens) + ' / ' + fmt(r.output_tokens), r.exec_ms === null ? '-' : fmt(r.exec_ms) + ' ms', r.error_code || ''].forEach(function (v) { tr.appendChild(el('td', String(v))); });
        tb.appendChild(tr);
      });
    }).catch(function () { /* il monitor non blocca la pagina */ });
  }

  // ---------- Avvio ----------
  A.api('/api/auth/me').then(function (r) {
    if (r.user.role !== 'admin') { throw Object.assign(new Error('Questa pagina richiede il ruolo amministratore.'), { status: 403 }); }
    return load().then(refreshMonitor);
  }).then(function () { setInterval(refreshMonitor, 5000); }).catch(function (e) {
    if (e.status === 401) { location.replace(A.base + '/'); return; }
    showError('page-error', errText(e));
  });
})();
