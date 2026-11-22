(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var pid = null, files = [], cur = null, editing = false, isAdmin = false;
  var OPLAB = { CREATE: 'Creato', UPDATE: 'Sostituito', PATCH: 'Patch', DELETE: 'Eliminato', RESTORE: 'Ripristino', SYNC: 'Sincronizzato' };

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function showError(id, msg) { var b = $(id); b.textContent = msg || ''; b.hidden = !msg; }
  function errText(e) { var l = [e.message]; Object.keys(e.details || {}).forEach(function (k) { if (typeof e.details[k] === 'string') { l.push(e.details[k]); } }); if (e.ref) { l.push('Riferimento log: ' + e.ref); } return l.join('\n'); }
  function kb(n) { return n < 1024 ? n + ' B' : (n / 1024).toFixed(1) + ' KB'; }
  function btn(label, fn, cls) { var b = el('button', label, cls || 'secondary small'); b.type = 'button'; b.onclick = fn; return b; }

  // ---------------------------------------------------------------- albero dei file
  function buildTree(list) {
    var root = { d: {}, f: [] };
    list.forEach(function (f) {
      var parts = f.path.split('/'), node = root;
      for (var i = 0; i < parts.length - 1; i++) { node = node.d[parts[i]] = node.d[parts[i]] || { d: {}, f: [] }; }
      node.f.push({ name: parts[parts.length - 1], file: f });
    });
    return root;
  }
  function renderNode(node, host, depth) {
    Object.keys(node.d).sort().forEach(function (name) {
      var det = document.createElement('details'); det.open = depth < 2;
      det.appendChild(el('summary', name)); renderNode(node.d[name], det, depth + 1); host.appendChild(det);
    });
    node.f.sort(function (a, b) { return a.name < b.name ? -1 : 1; }).forEach(function (x) {
      var b = el('button', x.name, 'filelink' + (cur && cur.id === x.file.id ? ' is-current' : '')); b.type = 'button';
      b.appendChild(el('small', 'v' + x.file.version_no)); b.title = x.file.path + ' — ' + x.file.author + (x.file.task_number ? ' (task #' + x.file.task_number + ')' : '');
      b.onclick = function () { openFile(x.file.id); }; host.appendChild(b);
    });
  }
  function loadTree() {
    return A.api('/api/ws/projects/' + pid + '/tree').then(function (d) {
      files = d.files;
      var host = $('tree'); host.textContent = '';
      if (!files.length) { host.appendChild(el('p', 'Nessun file ancora. Gli agenti con permesso di scrittura li creano durante i task, oppure creane uno a mano.', 'hint')); }
      renderNode(buildTree(files), host, 0);
      $('ws-summary').textContent = files.length + ' file · ' + kb(d.total_bytes);
      $('x-zip').href = A.base + '/api/ws/projects/' + pid + '/export'; $('x-zip').hidden = !files.length;
      // se un agente ha aggiornato il file aperto (e non lo stai modificando) lo ricarico
      if (cur && !editing) {
        var t = files.filter(function (f) { return f.id === cur.id; })[0];
        if (t && Number(t.version_no) !== Number(cur.version_no)) { openFile(cur.id, null, true); }
      }
    });
  }

  // ---------------------------------------------------------------- visualizzatore
  function renderCode(content, hitLine) {
    var ol = $('code'); ol.textContent = '';
    var lines = content.replace(/\r\n/g, '\n').split('\n');
    if (lines.length && lines[lines.length - 1] === '') { lines.pop(); }
    lines.slice(0, 3000).forEach(function (l, i) { var li = document.createElement('li'); if (hitLine && i + 1 === hitLine) { li.className = 'hit'; li.id = 'hit-line'; } li.appendChild(el('code', l)); ol.appendChild(li); });
    if (lines.length > 3000) { ol.appendChild(el('li', '… (mostrate le prime 3000 righe su ' + lines.length + ': scarica il file per leggerlo tutto)')); }
    var h = $('hit-line'); if (h) { h.scrollIntoView({ block: 'center' }); }
  }
  function openFile(id, line, silent) {
    return A.api('/api/ws/files/' + id).then(function (d) {
      cur = d.file; editing = false;
      $('ws-empty').hidden = true; $('viewer').hidden = false; $('edit-form').hidden = true; $('code').hidden = false;
      if (!silent) { $('hist-wrap').hidden = true; $('diff-wrap').hidden = true; }
      $('v-path').textContent = cur.path;
      $('v-meta').textContent = 'Versione ' + cur.version_no + ' · ' + kb(Number(cur.size_bytes)) + ' · ' + cur.author + (cur.task_number ? ' (task #' + cur.task_number + ')' : '') + ' · ' + String(cur.updated_at).slice(0, 19) + ' UTC';
      showError('v-warn', Number(cur.disk_matches) ? '' : 'Il file su disco è diverso dall\'ultima versione registrata (modificato a mano o scrittura non riuscita). Usa «Registra la modifica su disco» per salvarlo come nuova versione.');
      renderCode(String(cur.content), line);
      var ac = $('v-actions'); ac.textContent = '';
      ac.appendChild(btn('Modifica', startEdit)); ac.appendChild(btn('Cronologia', loadHistory));
      var dl = el('a', 'Scarica', 'btn secondary'); dl.href = A.base + '/api/ws/files/' + cur.id + '/download'; ac.appendChild(dl);
      if (!Number(cur.disk_matches)) { ac.appendChild(btn('Registra la modifica su disco', function () { A.api('/api/ws/files/' + cur.id + '/sync', { method: 'POST', body: {} }).then(function () { return Promise.all([loadTree(), openFile(cur.id)]); }).catch(function (e) { showError('page-error', errText(e)); }); })); }
      if (isAdmin) { ac.appendChild(btn('Elimina', function () { if (confirm('Eliminare «' + cur.path + '»? Resta nella cronologia e si può ripristinare.')) { A.api('/api/ws/files/' + cur.id, { method: 'DELETE' }).then(function () { cur = null; $('viewer').hidden = true; $('ws-empty').hidden = false; return loadTree(); }).then(loadOps).catch(function (e) { showError('page-error', errText(e)); }); } })); }
      renderTreeActive();
    }).catch(function (e) { showError('page-error', errText(e)); });
  }
  function renderTreeActive() { Array.prototype.forEach.call(document.querySelectorAll('.filelink'), function (b) { b.classList.toggle('is-current', cur && b.title.indexOf(cur.path + ' —') === 0); }); }

  // ---------------------------------------------------------------- modifica
  function startEdit() { editing = true; $('code').hidden = true; $('edit-form').hidden = false; $('edit-text').value = cur.content; showError('edit-error', ''); $('edit-text').focus(); }
  $('edit-cancel').addEventListener('click', function () { editing = false; $('edit-form').hidden = true; $('code').hidden = false; });
  $('edit-form').addEventListener('submit', function (ev) {
    ev.preventDefault(); showError('edit-error', '');
    A.api('/api/ws/files/' + cur.id, { method: 'PUT', body: { content: $('edit-text').value, message: $('edit-msg').value } })
      .then(function () { $('edit-msg').value = ''; return Promise.all([loadTree(), openFile(cur.id), loadOps()]); }).catch(function (e) { showError('edit-error', errText(e)); });
  });

  // ---------------------------------------------------------------- cronologia e differenze
  function loadHistory() {
    A.api('/api/ws/files/' + cur.id + '/history').then(function (d) {
      var tb = $('hist').tBodies[0]; tb.textContent = ''; $('hist-wrap').hidden = false;
      d.history.forEach(function (h) {
        var tr = document.createElement('tr'); var isCur = Number(h.version_no) === Number(cur.version_no);
        [(isCur ? 'v' + h.version_no + ' (attuale)' : 'v' + h.version_no), OPLAB[h.operation] || h.operation, h.author, h.task_number ? '#' + h.task_number : '-', String(h.created_at).slice(0, 19), h.message || ''].forEach(function (v) { tr.appendChild(el('td', v)); });
        var td = document.createElement('td');
        td.appendChild(btn('Vedi', function () { A.api('/api/ws/files/' + cur.id + '/versions/' + h.version_no).then(function (v) { renderCode(v.version.content); $('v-meta').textContent = 'Stai vedendo la versione ' + h.version_no + ' (non e\' quella attuale)'; }).catch(function (e) { showError('page-error', errText(e)); }); }));
        if (!isCur) {
          td.appendChild(document.createTextNode(' ')); td.appendChild(btn('Confronta con l\'attuale', function () { showDiff(h.version_no); }));
          td.appendChild(document.createTextNode(' ')); td.appendChild(btn('Ripristina', function () { if (confirm('Ripristinare la versione ' + h.version_no + '? Verrà creata una nuova versione.')) { A.api('/api/ws/files/' + cur.id + '/restore', { method: 'POST', body: { version_no: h.version_no } }).then(function () { return Promise.all([loadTree(), openFile(cur.id), loadOps()]); }).catch(function (e) { showError('page-error', errText(e)); }); } }));
        }
        tr.appendChild(td); tb.appendChild(tr);
      });
    }).catch(function (e) { showError('page-error', errText(e)); });
  }
  function showDiff(from) {
    A.api('/api/ws/files/' + cur.id + '/diff?from=' + from + '&to=current').then(function (d) {
      $('diff-wrap').hidden = false; var pre = $('diff'); pre.textContent = '';
      if (d.too_large) { pre.appendChild(el('span', 'Il confronto è troppo grande per essere mostrato: scarica le due versioni.', 'skip')); return; }
      $('diff-title').textContent = 'Differenze: versione ' + from + ' → attuale (+' + d.diff.added + ' −' + d.diff.removed + ')';
      var L = d.diff.lines, show = new Array(L.length).fill(false);
      L.forEach(function (l, i) { if (l.t !== ' ') { for (var k = Math.max(0, i - 3); k <= Math.min(L.length - 1, i + 3); k++) { show[k] = true; } } });
      var skipped = false;
      L.forEach(function (l, i) {
        if (!show[i]) { if (!skipped) { pre.appendChild(el('span', '⋯', 'skip')); skipped = true; } return; }
        skipped = false; pre.appendChild(el('span', (l.t === ' ' ? '  ' : l.t + ' ') + l.text, l.t === '+' ? 'add' : (l.t === '-' ? 'del' : '')));
      });
      if (!d.diff.added && !d.diff.removed) { pre.appendChild(el('span', 'Nessuna differenza.', 'skip')); }
      $('diff-wrap').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }).catch(function (e) { showError('page-error', errText(e)); });
  }

  // ---------------------------------------------------------------- ricerca, nuovo file, registro
  $('search-form').addEventListener('submit', function (ev) {
    ev.preventDefault(); var q = $('search-q').value.trim(); var ul = $('search-results');
    if (q.length < 2) { ul.hidden = true; return; }
    A.api('/api/ws/projects/' + pid + '/search?q=' + encodeURIComponent(q)).then(function (d) {
      ul.textContent = ''; ul.hidden = false;
      if (!d.results.length) { ul.appendChild(el('li', 'Nessun risultato.', 'hint')); }
      d.results.forEach(function (r) {
        var li = document.createElement('li'); var b = el('button', r.path); b.type = 'button';
        (r.matches.length ? r.matches : [{ line: 0, text: '(nel nome del file)' }]).forEach(function (m) { b.appendChild(el('small', (m.line ? m.line + ': ' : '') + m.text)); });
        b.onclick = function () { openFile(r.id, r.matches.length ? r.matches[0].line : null); }; li.appendChild(b); ul.appendChild(li);
      });
    }).catch(function (e) { showError('page-error', errText(e)); });
  });
  $('new-form').addEventListener('submit', function (ev) {
    ev.preventDefault(); showError('new-error', '');
    A.api('/api/ws/projects/' + pid + '/files', { method: 'POST', body: A.formData(ev.target) }).then(function (r) {
      ev.target.reset(); return loadTree().then(function () { return loadOps(); }).then(function () { if (r.file && r.file.file_id) { return openFile(r.file.file_id); } });
    }).catch(function (e) { showError('new-error', errText(e)); });
  });
  function loadOps() {
    return A.api('/api/ws/projects/' + pid + '/operations').then(function (d) {
      var tb = $('ops').tBodies[0]; tb.textContent = '';
      if (!d.operations.length) { var r0 = document.createElement('tr'); var c0 = el('td', 'Nessuna operazione.'); c0.colSpan = 7; r0.appendChild(c0); tb.appendChild(r0); }
      d.operations.forEach(function (o) {
        var tr = document.createElement('tr');
        tr.appendChild(el('td', String(o.created_at).slice(5, 19)));
        var td = document.createElement('td'); td.appendChild(el('span', o.status === 'APPLIED' ? 'Applicata' : 'Rifiutata', 'badge ' + (o.status === 'APPLIED' ? 'completed' : 'failed'))); tr.appendChild(td);
        tr.appendChild(el('td', o.operation)); tr.appendChild(el('td', o.path, 'mono mid')); tr.appendChild(el('td', o.author)); tr.appendChild(el('td', o.task_number ? '#' + o.task_number : '-')); tr.appendChild(el('td', o.detail || '', 'mid'));
        tb.appendChild(tr);
      });
    });
  }

  // ---------------------------------------------------------------- avvio
  function selectProject(id) {
    pid = id; cur = null; $('viewer').hidden = true; $('ws-empty').hidden = false; $('search-results').hidden = true;
    history.replaceState(null, '', A.base + '/files?project=' + id);
    return Promise.all([loadTree(), loadOps()]);
  }
  $('project-select').addEventListener('change', function () { selectProject(Number(this.value)).catch(function (e) { showError('page-error', errText(e)); }); });

  A.api('/api/auth/me').then(function (r) {
    isAdmin = r.user.role === 'admin';
    return A.api('/api/projects');
  }).then(function (d) {
    var sel = $('project-select');
    if (!d.projects.length) { $('ws-empty').textContent = 'Nessun progetto: creane uno dalla pagina Progetti.'; return null; }
    d.projects.forEach(function (p) { var o = el('option', p.name); o.value = p.id; sel.appendChild(o); });
    var q = Number(new URLSearchParams(location.search).get('project'));
    sel.value = d.projects.some(function (p) { return Number(p.id) === q; }) ? String(q) : String(d.projects[0].id);
    return selectProject(Number(sel.value)).then(function () {
      setInterval(function () { if (!editing && pid) { loadTree().catch(function () {}); loadOps().catch(function () {}); } }, 6000);
    });
  }).catch(function (e) {
    if (e.status === 401 || e.status === 403) { location.replace(A.base + '/'); return; }
    showError('page-error', errText(e));
  });
})();
