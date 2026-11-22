(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var PHASE = { reception: 'Ricezione', analysis: 'Analisi', architecture: 'Progettazione', planning: 'Pianificazione', design: 'Design', development: 'Sviluppo', review: 'Revisione', testing: 'Testing', security: 'Sicurezza', fixes: 'Correzioni', validation: 'Validazione', delivery: 'Consegna' };
  var PSTATUS = { PLANNING: 'In pianificazione', AWAITING_APPROVAL: 'Attende approvazione', RUNNING: 'In esecuzione', PAUSED: 'In pausa' };
  var ASTATUS = { idle: 'Liberi', working: 'Al lavoro', waiting: 'In attesa', blocked: 'Bloccati', error: 'In errore', offline: 'Offline' };
  var ADOT = { idle: 'ok', working: 'work', waiting: 'warn', blocked: 'bad', error: 'bad', offline: '' };

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function fmt(n) { return n === null || n === undefined ? '-' : Number(n).toLocaleString('it-IT'); }
  function stat(label, value, cls) { var d = el('div', null, 'stat' + (cls ? ' ' + cls : '')); d.appendChild(el('b', value, 'mono')); d.appendChild(el('span', label)); return d; }

  $('all-projects').href = A.base + '/projects'; $('all-agents').href = A.base + '/agents';
  $('ai-link').href = A.base + '/providers'; $('all-activity').href = A.base + '/activity';

  function render(d) {
    $('page-error').hidden = true;
    // Attenzione
    var ul = $('attn'); ul.textContent = '';
    if (!d.attention.length) { ul.appendChild(el('li', 'Nessuna azione richiesta in questo momento.', 'ok')); }
    d.attention.forEach(function (a) {
      var li = el('li', null, a.kind === 'task_failed' || a.kind === 'no_worker' ? 'bad' : '');
      li.appendChild(el('span', a.text));
      if (a.project_id) { var l = el('a', 'Apri', 'linkbtn'); l.href = A.base + '/projects/' + a.project_id; li.appendChild(l); }
      ul.appendChild(li);
    });

    // Prima configurazione
    var pending = d.setup.filter(function (s) { return !s.done; });
    $('setup-block').hidden = pending.length === 0;
    var sl = $('setup'); sl.textContent = '';
    d.setup.forEach(function (s) {
      var li = el('li', null, s.done ? 'done' : ''); li.appendChild(el('span', s.done ? '✓' : '', 'box'));
      var t = el('span'); if (s.done) { t.textContent = s.label; } else { var a = el('a', s.label, 'linkbtn'); a.href = A.base + s.link; t.appendChild(a); }
      li.appendChild(t); sl.appendChild(li);
    });

    // Indicatori
    var k = $('kpis'); k.textContent = '';
    var pc = d.projects.counts, t = d.tasks, ac = d.agents.counts;
    k.appendChild(stat('Progetti in corso', String((pc.RUNNING || 0) + (pc.PLANNING || 0) + (pc.AWAITING_APPROVAL || 0))));
    k.appendChild(stat('Task in esecuzione', String(t.RUNNING || 0)));
    k.appendChild(stat('Task pronti', String(t.READY || 0), (t.READY || 0) && !d.workers_alive ? 'warn' : ''));
    k.appendChild(stat('Da controllare', String((t.BLOCKED || 0) + (t.FAILED || 0) + (t.REVIEW || 0)), ((t.BLOCKED || 0) + (t.FAILED || 0)) ? 'bad' : ''));
    k.appendChild(stat('Agenti al lavoro', String(ac.working || 0)));
    k.appendChild(stat('Worker attivi', String(d.workers_alive), d.workers_alive ? '' : 'warn'));

    // Progetti
    var pj = $('projects'); pj.textContent = '';
    if (!d.projects.active.length) { pj.appendChild(el('p', 'Nessun progetto attivo.', 'hint')); }
    d.projects.active.forEach(function (p) {
      var row = el('div', null, 'projrow');
      var left = el('div'); var a = el('a', p.name); a.href = A.base + '/projects/' + p.id; left.appendChild(a);
      left.appendChild(el('small', (PSTATUS[p.status] || p.status) + ' · ' + (PHASE[p.phase] || p.phase) + ' · ' + p.tasks_done + '/' + p.tasks_total + ' task', 'block-small'));
      var bar = el('div', null, 'bar'); var sp = document.createElement('span'); var tot = Number(p.tasks_total); sp.style.width = (tot ? Math.round(Number(p.tasks_done) / tot * 100) : 0) + '%'; bar.appendChild(sp);
      row.appendChild(left); row.appendChild(bar); pj.appendChild(row);
    });

    // Agenti
    var lg = $('agent-legend'); lg.textContent = '';
    Object.keys(ASTATUS).forEach(function (s) {
      var sp = el('span'); sp.appendChild(el('span', null, 'dot ' + ADOT[s])); sp.appendChild(document.createTextNode((ac[s] || 0) + ' ' + ASTATUS[s].toLowerCase())); lg.appendChild(sp);
    });
    var ag = $('agents'); ag.textContent = '';
    if (!d.agents.working.length) { ag.appendChild(el('p', 'Nessun agente al lavoro.', 'hint')); }
    d.agents.working.forEach(function (a) {
      var c = el('div', null, 'agentcard'); var s = el('strong'); s.appendChild(el('span', null, 'dot work')); s.appendChild(document.createTextNode(a.name)); c.appendChild(s);
      c.appendChild(el('small', a.task_number ? 'Task #' + a.task_number + ': ' + a.task_title : a.role_name)); ag.appendChild(c);
    });

    // Provider AI
    var ai = $('ai'); ai.textContent = '';
    if (!d.ai) { ai.appendChild(el('p', 'Nessun provider configurato.', 'hint')); }
    else {
      var near = d.ai.current_rpm >= d.ai.limits.operating_threshold;
      var st = el('div', null, 'stats');
      st.appendChild(stat('RPM / soglia', d.ai.current_rpm + ' / ' + d.ai.limits.operating_threshold, near ? 'warn' : ''));
      st.appendChild(stat('In corso', String(d.ai.in_flight)));
      st.appendChild(stat('In coda', String(d.ai.queue.QUEUED || 0)));
      st.appendChild(stat('Errori 429 (24 h)', String(d.ai.last_24h.http_429), d.ai.last_24h.http_429 ? 'warn' : ''));
      st.appendChild(stat('Falliti (24 h)', String(d.ai.last_24h.failed), d.ai.last_24h.failed ? 'bad' : ''));
      st.appendChild(stat('Token in/out (24 h)', fmt(d.ai.last_24h.input_tokens) + ' / ' + fmt(d.ai.last_24h.output_tokens)));
      ai.appendChild(st);
      if (d.ai.blocked_keys) { ai.appendChild(el('p', d.ai.blocked_keys + ' chiave/i in pausa per limite di richieste.', 'error')); }
      if (d.ai.last_24h.truncated_responses) { ai.appendChild(el('p', d.ai.last_24h.truncated_responses + ' risposta/e troncata/e dal limite di output nelle ultime 24 ore.', 'hint')); }
    }

    // Eventi
    var ev = $('events'); ev.textContent = '';
    if (!d.events.length) { ev.appendChild(el('li', 'Nessuna attività registrata.', 'check pending')); }
    d.events.slice().reverse().forEach(function (x) {
      var li = el('li', null, 'act'); li.appendChild(el('div', x.created_at.slice(11, 19) + ' UTC · ' + x.event_type)); li.appendChild(el('div', x.message)); ev.appendChild(li);
    });
  }

  function load() {
    return A.api('/api/dashboard').then(render).catch(function (e) {
      if (e.status === 401 || e.status === 403) { location.replace(A.base + '/'); return; }
      var b = $('page-error'); b.textContent = e.message + (e.ref ? '\nRiferimento log: ' + e.ref : '') + '\nSe hai appena aggiornato i file, applica gli aggiornamenti del database dal banner in alto.'; b.hidden = false;
    });
  }
  load(); setInterval(load, 5000);
})();
