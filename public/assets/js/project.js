(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var pid = Number(location.pathname.replace(/\/+$/, '').split('/').pop());
  var PHASE = { reception: 'Ricezione', analysis: 'Analisi', architecture: 'Progettazione', planning: 'Pianificazione', design: 'Design', development: 'Sviluppo', review: 'Revisione', testing: 'Testing', security: 'Sicurezza', fixes: 'Correzioni', validation: 'Validazione', delivery: 'Consegna' };
  var STATUS = { PLANNING: 'In pianificazione', AWAITING_APPROVAL: 'Attende approvazione', RUNNING: 'In esecuzione', PAUSED: 'In pausa', COMPLETED: 'Completato', CANCELLED: 'Annullato' };
  var TSTATUS = { PENDING: 'In attesa', READY: 'Pronto', QUEUED: 'In coda', RUNNING: 'In corso', WAITING: 'In attesa input', BLOCKED: 'Bloccato', REVIEW: 'Da approvare', FAILED: 'Fallito', CANCELLED: 'Annullato', COMPLETED: 'Completato' };
  var openTask = null, lastEvent = 0, lastMsg = 0, busy = false, polls = 0, isAdmin = false;
  var allTasks = [], hideDone = true; // di default i task completati/annullati sono nascosti: con molti task si trova prima la chat e cio' che serve attenzione

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function showError(id, msg) { var b = $(id); b.textContent = msg || ''; b.hidden = !msg; }
  function errText(e) {
    var lines = [e.message];
    Object.keys(e.details || {}).forEach(function (k) { if (typeof e.details[k] === 'string') { lines.push(k + ': ' + e.details[k]); } });
    if (e.ref) { lines.push('Riferimento log: ' + e.ref); }
    return lines.join('\n');
  }
  function btn(label, fn, cls) { var b = el('button', label, cls || 'secondary'); b.type = 'button'; b.onclick = fn; return b; }
  function act(path, body, confirmMsg) {
    if (confirmMsg && !confirm(confirmMsg)) { return Promise.resolve(); }
    return A.api(path, { method: 'POST', body: body || {} }).then(load).catch(function (e) { showError('page-error', errText(e)); });
  }
  function stat(label, value, cls) { var d = el('div', null, 'stat' + (cls ? ' ' + cls : '')); d.appendChild(el('b', value)); d.appendChild(el('span', label)); return d; }

  // ---------- Progetto e task ----------
  function load() {
    return A.api('/api/projects/' + pid).then(function (d) {
      var p = d.project;
      $('p-name').textContent = p.name;
      $('p-meta').textContent = (STATUS[p.status] || p.status) + ' · fase: ' + (PHASE[p.phase] || p.phase) + ' · creato il ' + p.created_at + ' UTC';
      var st = $('p-stats'); st.textContent = '';
      st.appendChild(stat('Avanzamento', d.progress + '%'));
      ['COMPLETED', 'RUNNING', 'READY', 'PENDING', 'REVIEW'].forEach(function (k) { st.appendChild(stat(TSTATUS[k], String(d.counts[k] || 0))); });
      st.appendChild(stat('Da controllare (bloccati/falliti)', String(d.attention), d.attention ? 'bad' : ''));
      $('p-plan').textContent = p.plan_summary ? 'Piano: ' + p.plan_summary : (p.status === 'PLANNING' ? 'Gli agenti stanno analizzando e pianificando. Avvia un worker per procedere.' : '');
      var ac = $('p-actions'); ac.textContent = '';
      if (p.status === 'AWAITING_APPROVAL') { ac.appendChild(btn('Approva il piano e avvia', function () { act('/api/projects/' + pid + '/approve'); }, 'primary')); }
      if (['PLANNING', 'AWAITING_APPROVAL', 'RUNNING'].indexOf(p.status) !== -1) { ac.appendChild(btn('Pausa', function () { act('/api/projects/' + pid + '/pause'); })); }
      if (p.status === 'PAUSED') { ac.appendChild(btn('Riprendi', function () { act('/api/projects/' + pid + '/resume'); })); }
      if (['COMPLETED', 'CANCELLED'].indexOf(p.status) === -1) { ac.appendChild(btn('Annulla il progetto', function () { act('/api/projects/' + pid + '/cancel', {}, 'Annullare il progetto? I task non iniziati vengono annullati.'); })); }
      if (['COMPLETED', 'CANCELLED'].indexOf(p.status) !== -1) { ac.appendChild(btn('Riapri il progetto', function () { act('/api/projects/' + pid + '/reopen'); }, 'primary')); }
      if (isAdmin) {
        ac.appendChild(btn('Elimina il progetto', function () {
          if (!confirm('Eliminare definitivamente «' + p.name + '» con tutti i suoi task, risultati e comunicazioni?\nL\'operazione non si può annullare.')) { return; }
          A.api('/api/projects/' + pid, { method: 'DELETE' }).then(function () { location.assign(A.base + '/projects'); }).catch(function (e) { showError('page-error', errText(e)); });
        }));
      }
      var wl = el('a', 'Apri il workspace', 'btn secondary'); wl.href = A.base + '/files?project=' + pid; ac.appendChild(wl);
      var xr = el('a', 'Esporta report (Markdown)', 'btn secondary'); xr.href = A.base + '/api/export/project/' + pid + '?format=md'; ac.appendChild(xr);
      var xj = el('a', 'Esporta dati (JSON)', 'btn secondary'); xj.href = A.base + '/api/export/project/' + pid + '?format=json'; ac.appendChild(xj);
      renderTasks(d.tasks);
      if (openTask !== null) { showTask(openTask, true); }
    }).catch(function (e) { showError('page-error', errText(e)); });
  }

  function renderTasks(tasks) {
    allTasks = tasks;
    var visible = hideDone ? tasks.filter(function (t) { return t.status !== 'COMPLETED' && t.status !== 'CANCELLED'; }) : tasks;
    var tb = $('tasks').tBodies[0]; tb.textContent = '';
    visible.forEach(function (t) {
      var tr = document.createElement('tr');
      tr.appendChild(el('td', '#' + t.number));
      var tdT = el('td', null, 'mid'); tdT.appendChild(el('strong', t.title)); tdT.appendChild(el('small', (PHASE[t.phase] || t.phase) + ' · priorità ' + t.priority + (t.needs_approval ? ' · richiede approvazione' : ''), 'block-small'));
      if (t.last_error && ['FAILED', 'BLOCKED', 'READY'].indexOf(t.status) !== -1) { tdT.appendChild(el('small', t.last_error, 'block-small')); }
      tr.appendChild(tdT);
      tr.appendChild(el('td', t.agent_name));
      var tdS = document.createElement('td'); tdS.appendChild(el('span', TSTATUS[t.status] || t.status, 'badge ' + t.status.toLowerCase())); tr.appendChild(tdS);
      tr.appendChild(el('td', t.depends_on.length ? t.depends_on.map(function (x) { return '#' + x; }).join(', ') : '-'));
      tr.appendChild(el('td', t.attempts + '/' + t.max_attempts));
      var tdB = document.createElement('td'); tdB.appendChild(btn('Apri', function () { openTask = t.id; showTask(t.id, false); })); tr.appendChild(tdB);
      tb.appendChild(tr);
    });
    if (!tb.children.length) { var r0 = document.createElement('tr'); var c0 = el('td', tasks.length ? 'Nessun task con questo filtro.' : 'Nessun task.'); c0.colSpan = 7; r0.appendChild(c0); tb.appendChild(r0); }
    var hidden = tasks.length - visible.length;
    $('task-filter-info').textContent = hidden > 0 ? hidden + (hidden === 1 ? ' task nascosto (completato/annullato).' : ' task nascosti (completati/annullati).') : '';
    $('task-filter-toggle').textContent = hideDone ? 'Mostra anche completati e annullati' : 'Nascondi completati e annullati';
  }
  $('task-filter-toggle').addEventListener('click', function () { hideDone = !hideDone; renderTasks(allTasks); });

  function showTask(id, silent) {
    return A.api('/api/tasks/' + id).then(function (d) {
      var t = d.task;
      $('task-detail').hidden = false;
      $('td-title').textContent = '#' + t.number + ' ' + t.title;
      $('td-meta').textContent = (TSTATUS[t.status] || t.status) + ' · ' + t.agent_name + ' · fase ' + (PHASE[t.phase] || t.phase) + ' · da: ' +
        (d.depends_on.map(function (x) { return '#' + x.number + ' (' + (TSTATUS[x.status] || x.status) + ')'; }).join(', ') || 'nessuno') + ' · sblocca: ' + (d.dependents.map(function (x) { return '#' + x.number; }).join(', ') || 'nessuno');
      showError('td-error', t.last_error || '');
      var ac = $('td-actions'); ac.textContent = '';
      if (t.status === 'FAILED' || t.status === 'BLOCKED') { ac.appendChild(btn('Riprova', function () { act('/api/tasks/' + t.id + '/retry'); }, 'primary')); }
      if (t.status === 'COMPLETED' && ['READY', 'RUNNING'].indexOf(t.status) === -1) {
        ac.appendChild(btn('Riesegui', function () { act('/api/tasks/' + t.id + '/rerun', {}, 'Rieseguire questo task? Quelli che dipendono da lui e non sono ancora partiti aspetteranno il nuovo risultato; quelli già completati non vengono rieseguiti.'); }));
      }
      var mp = $('manual-plan'); mp.hidden = !(t.phase === 'planning' && ['FAILED', 'BLOCKED', 'READY'].indexOf(t.status) !== -1);
      if (t.phase === 'planning' && ['FAILED', 'BLOCKED'].indexOf(t.status) !== -1) {
        if (d.results.length) { ac.appendChild(btn('Rielabora il risultato salvato', function () { act('/api/tasks/' + t.id + '/apply-plan', {}); }, 'primary')); }
      }
      if (t.phase === 'review' && (t.status === 'BLOCKED' || t.status === 'FAILED') && d.results.length) {
        ac.appendChild(btn('Approva comunque (con riserve)', function () { act('/api/tasks/' + t.id + '/accept', {}, 'Accettare la revisione così com\'è? I rilievi restano scritti nel risultato e il lavoro prosegue.'); }));
        if (t.status === 'BLOCKED') { ac.appendChild(btn('Avvia un altro ciclo di correzioni', function () { act('/api/tasks/' + t.id + '/extend-review', {}, 'Creare un altro task di correzione e una nuova revisione?'); })); }
      }
      if (t.status === 'REVIEW') {
        ac.appendChild(btn('Approva', function () { act('/api/tasks/' + t.id + '/approve'); }, 'primary'));
        ac.appendChild(btn('Respingi con feedback', function () { var fb = prompt('Cosa va corretto?'); if (fb) { act('/api/tasks/' + t.id + '/reject', { feedback: fb }); } }));
      }
      if (['RUNNING', 'COMPLETED', 'CANCELLED'].indexOf(t.status) === -1) { ac.appendChild(btn('Annulla task', function () { act('/api/tasks/' + t.id + '/cancel', {}, 'Annullare il task?'); })); }
      if (d.results.length) { var dl = el('a', 'Scarica il risultato', 'btn secondary'); dl.href = A.base + '/api/export/task/' + t.id; ac.appendChild(dl); }
      var last = d.results[0];
      $('td-result').textContent = last ? last.content + (d.results.length > 1 ? '\n\n[' + (d.results.length - 1) + ' risultati precedenti non mostrati]' : '') : 'Nessun risultato ancora.';
      var ul = $('td-log'); ul.textContent = '';
      d.attempts.forEach(function (a) { var li = el('li', null, 'act'); li.appendChild(el('div', a.started_at + ' UTC')); li.appendChild(el('div', 'Tentativo ' + a.attempt_no + ': ' + a.status + (a.error ? ' - ' + a.error : ''))); ul.appendChild(li); });
      d.logs.forEach(function (l) { var li = el('li', null, 'act'); li.appendChild(el('div', l.created_at + ' UTC')); li.appendChild(el('div', l.level + ': ' + l.message)); ul.appendChild(li); });
      if (!silent) { $('task-detail').scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    }).catch(function (e) { showError('page-error', errText(e)); });
  }

  // ---------- Task manuale ----------
  $('task-form').addEventListener('submit', function (ev) {
    ev.preventDefault(); showError('task-error', '');
    var f = A.formData(ev.target);
    var body = { project_id: pid, title: f.title, description: f.description, agent_id: Number(f.agent_id), phase: f.phase, priority: Number(f.priority),
      depends_on: f.depends_on.split(',').map(function (s) { return Number(s.trim()); }).filter(function (n) { return n > 0; }) };
    A.api('/api/tasks', { method: 'POST', body: body }).then(function () { ev.target.reset(); return load(); }).catch(function (e) { showError('task-error', errText(e)); });
  });

  // ---------- Conversazione e comunicazioni ----------
  function addMsg(ul, m, withMeta) {
    var li = el('li', null, 'msg' + (m.sender_type === 'user' ? ' me' : ''));
    var who = m.sender_type === 'user' ? 'Tu' : (m.sender_name || 'Sistema');
    var head = el('div'); head.appendChild(el('strong', who + (withMeta && m.recipient_name ? ' → ' + m.recipient_name : '')));
    head.appendChild(el('small', m.message_type + (m.task_number ? ' · task #' + m.task_number : '') + ' · ' + m.created_at.slice(11, 19), 'block-small'));
    li.appendChild(head); li.appendChild(el('div', m.content, 'body')); ul.appendChild(li);
  }
  function loadMessages() {
    return A.api('/api/projects/' + pid + '/messages?after=' + lastMsg).then(function (d) {
      d.messages.forEach(function (m) {
        lastMsg = Math.max(lastMsg, Number(m.id));
        if (m.visibility === 'user') { addMsg($('chat'), m, false); } else { addMsg($('comms'), m, true); }
      });
    }).catch(function () {});
  }
  $('chat-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var input = $('chat-input'), msg = input.value.trim();
    if (!msg) { return; }
    var b = $('chat-btn'); b.disabled = true; b.textContent = 'Il PM sta rispondendo…'; input.disabled = true;
    A.api('/api/projects/' + pid + '/chat', { method: 'POST', body: { message: msg } }).then(function (r) {
      input.value = '';
      if (r.request.status !== 'COMPLETED') { showError('page-error', 'Il PM non ha risposto: ' + (r.request.error_message || r.request.status)); }
    }).catch(function (e) { showError('page-error', errText(e)); })
      .then(function () { b.disabled = false; b.textContent = 'Invia'; input.disabled = false; return loadMessages(); });
  });

  // ---------- Proposte del PM ----------
  function loadProposals() {
    return A.api('/api/projects/' + pid + '/proposals').then(function (d) {
      var host = $('proposals'); host.textContent = '';
      if (!d.proposals.length) { host.appendChild(el('p', 'Nessuna proposta ancora.', 'hint')); return; }
      d.proposals.forEach(function (p) {
        var box = el('div', null, 'block');
        box.appendChild(el('strong', (p.status === 'PENDING' ? 'Da approvare' : (p.status === 'APPROVED' ? 'Approvata' : 'Scartata')) + ' · ' + String(p.created_at).slice(0, 16) + ' UTC'));
        box.appendChild(el('p', 'Richiesta: ' + p.request_text, 'hint'));
        box.appendChild(el('p', p.summary || ''));
        var ul = document.createElement('ul');
        p.tasks.forEach(function (t) {
          var deps = (t.depends_existing || []).map(function (n) { return '#' + n; }).concat(t.depends_on || []);
          ul.appendChild(el('li', t.title + ' — ' + t.role + ', fase ' + (PHASE[t.phase] || t.phase) + (deps.length ? ', dopo: ' + deps.join(', ') : '')));
        });
        box.appendChild(ul);
        if (p.status === 'PENDING') {
          var row = el('div', null, 'row');
          row.appendChild(btn('Approva e crea i task', function () { act('/api/proposals/' + p.id + '/approve', {}).then(loadProposals); }, 'primary'));
          row.appendChild(btn('Scarta', function () { act('/api/proposals/' + p.id + '/reject', {}).then(loadProposals); }));
          box.appendChild(row);
        }
        host.appendChild(box);
      });
    }).catch(function () {});
  }
  $('change-btn').addEventListener('click', function () {
    var input = $('chat-input'), msg = input.value.trim();
    if (!msg) { showError('page-error', 'Scrivi cosa vuoi modificare o migliorare.'); return; }
    var b = this; b.disabled = true; b.textContent = 'Il PM sta pianificando…'; input.disabled = true; showError('page-error', '');
    A.api('/api/projects/' + pid + '/change-request', { method: 'POST', body: { message: msg } }).then(function (r) {
      input.value = '';
      if (r.kind === 'proposal') { showError('page-error', ''); }
    }).catch(function (e) { showError('page-error', errText(e)); })
      .then(function () { b.disabled = false; b.textContent = 'Chiedi modifiche al PM'; input.disabled = false; return Promise.all([loadMessages(), loadProposals()]); });
  });
  $('manual-plan-btn').addEventListener('click', function () {
    var text = $('manual-plan-text').value.trim();
    if (!text || openTask === null) { return; }
    A.api('/api/tasks/' + openTask + '/apply-plan', { method: 'POST', body: { text: text } }).then(function () { $('manual-plan-text').value = ''; return load(); })
      .catch(function (e) { showError('td-error', errText(e)); });
  });

  // ---------- Eventi ----------
  function loadEvents(initial) {
    var q = initial ? '/api/events?project_id=' + pid + '&limit=40' : '/api/events?project_id=' + pid + '&after=' + lastEvent;
    return A.api(q).then(function (d) {
      var ul = $('events');
      d.events.forEach(function (x) {
        var li = el('li', null, 'act'); li.appendChild(el('div', x.created_at.slice(11, 19) + ' UTC · ' + x.event_type)); li.appendChild(el('div', x.message));
        ul.insertBefore(li, ul.firstChild); lastEvent = Math.max(lastEvent, Number(x.id));
      });
      return d.events.length;
    }).catch(function () { return 0; });
  }

  function tick() {
    if (busy) { return; }
    busy = true;
    polls++;
    loadEvents(false).then(function (n) { return Promise.all([(n || polls % 2 === 0) ? load() : null, loadMessages(), polls % 3 === 0 ? loadProposals() : null]); }).then(function () { busy = false; }, function () { busy = false; });
  }

  A.api('/api/auth/me').then(function (r) {
    isAdmin = r.user.role === 'admin';
    return Promise.all([A.api('/api/agents'), A.api('/api/agents/meta')]);
  }).then(function (res) {
    res[0].agents.filter(function (a) { return Number(a.is_active) === 1; }).forEach(function (a) { var o = el('option', a.name + ' (' + a.role_name + ')'); o.value = a.id; $('t-agent').appendChild(o); });
    Object.keys(PHASE).forEach(function (k) { var o = el('option', PHASE[k]); o.value = k; if (k === 'development') { o.selected = true; } $('t-phase').appendChild(o); });
    return load();
  }).then(function () { return loadEvents(true); }).then(loadMessages).then(loadProposals).then(function () {
    // Aprire il progetto equivale a vedere gli avvisi che lo riguardano.
    A.api('/api/notifications/read', { method: 'POST', body: { project_id: pid } }).then(function () { if (A.notify) { A.notify.refresh(); } }).catch(function () {});
    setInterval(tick, 3000);
    A.engine.onStatus = function () { /* lo stato dei task si aggiorna con gli eventi */ };
  }).catch(function (e) {
    if (e.status === 401 || e.status === 403) { location.replace(A.base + '/'); return; }
    showError('page-error', errText(e));
  });
})();