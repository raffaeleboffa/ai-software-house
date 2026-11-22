(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var kinds = {};
  var agents = [];
  var me = null;
  var editing = null;
  var SCOPE = { agent: 'Agente', project: 'Progetto', company: 'Aziendale' };

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function showError(id, msg) { var b = $(id); b.textContent = msg || ''; b.hidden = !msg; }
  function errText(e) {
    var lines = [e.message];
    Object.keys(e.details || {}).forEach(function (k) { if (typeof e.details[k] === 'string') { lines.push(k + ': ' + e.details[k]); } });
    return lines.join('\n');
  }
  function agentName(id) { var a = agents.filter(function (x) { return Number(x.id) === Number(id); })[0]; return a ? a.name : '#' + id; }
  function fillAgents(sel, withAll) {
    sel.textContent = '';
    if (withAll) { var o0 = el('option', 'Tutti gli agenti'); o0.value = ''; sel.appendChild(o0); }
    agents.forEach(function (a) { var o = el('option', a.name); o.value = a.id; sel.appendChild(o); });
  }

  function updateKindOptions() {
    var scope = $('m-scope').value, sel = $('m-kind');
    sel.textContent = '';
    (kinds[scope] || []).forEach(function (k) { var o = el('option', k); o.value = k; sel.appendChild(o); });
    $('m-agent-wrap').hidden = scope !== 'agent';
    $('m-project-wrap').hidden = scope !== 'project';
  }
  $('m-scope').addEventListener('change', updateKindOptions);
  $('f-scope').addEventListener('change', function () { $('f-agent').hidden = this.value !== 'agent'; });

  $('x-memory').href = A.base + '/api/export/memory';

  function load() {
    var f = $('filter-form').elements;
    var qs = [];
    if (f.scope.value) { qs.push('scope=' + f.scope.value); }
    if (f.scope.value === 'agent' && f.scope_id.value) { qs.push('scope_id=' + f.scope_id.value); }
    if (f.q.value.trim()) { qs.push('q=' + encodeURIComponent(f.q.value.trim())); }
    return A.api('/api/memory' + (qs.length ? '?' + qs.join('&') : '')).then(function (d) {
      var tb = $('mem').tBodies[0]; tb.textContent = '';
      $('mem-info').textContent = d.entries.length ? d.entries.length + ' voci (max 50 mostrate).' : 'Nessuna voce.';
      d.entries.forEach(function (m) {
        var tr = document.createElement('tr');
        var scope = SCOPE[m.scope] + (m.scope === 'agent' ? ': ' + agentName(m.scope_id) : (m.scope === 'project' ? ' #' + m.scope_id : ''));
        tr.appendChild(el('td', scope)); tr.appendChild(el('td', m.kind));
        var tdT = el('td', null, 'mid'); tdT.appendChild(el('strong', m.title)); tdT.appendChild(el('small', (m.tags ? m.tags + ' · ' : '') + m.content.slice(0, 120) + (m.content.length > 120 ? '…' : ''), 'block-small'));
        tr.appendChild(tdT); tr.appendChild(el('td', String(m.importance))); tr.appendChild(el('td', String(m.use_count)));
        var tdA = document.createElement('td');
        var e = el('button', 'Modifica', 'secondary'); e.type = 'button'; e.onclick = function () { edit(m); };
        var d = el('button', 'Archivia', 'secondary'); d.type = 'button';
        d.onclick = function () { if (confirm('Archiviare «' + m.title + '»? Non verrà più inviata agli agenti.')) { A.api('/api/memory/' + m.id, { method: 'DELETE' }).then(load).catch(function (x) { showError('page-error', errText(x)); }); } };
        tdA.appendChild(e); tdA.appendChild(d); tr.appendChild(tdA); tb.appendChild(tr);
      });
    }).catch(function (e) { showError('page-error', errText(e)); });
  }
  $('filter-form').addEventListener('submit', function (ev) { ev.preventDefault(); load(); });

  function edit(m) {
    editing = m.id;
    var f = $('mem-form').elements;
    f.scope.value = m.scope; updateKindOptions(); f.scope.disabled = true;
    if (m.scope === 'agent') { f.agent_id.value = m.scope_id; f.agent_id.disabled = true; }
    if (m.scope === 'project') { f.project_id.value = m.scope_id; f.project_id.disabled = true; }
    f.kind.value = m.kind; f.title.value = m.title; f.content.value = m.content; f.tags.value = m.tags || ''; f.importance.value = m.importance;
    $('mem-form-title').textContent = 'Modifica voce #' + m.id; $('mem-cancel').hidden = false;
    $('mem-form').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  function resetForm() {
    editing = null; $('mem-form').reset();
    ['scope', 'agent_id', 'project_id'].forEach(function (n) { $('mem-form').elements[n].disabled = false; });
    updateKindOptions(); $('mem-form-title').textContent = 'Nuova voce'; $('mem-cancel').hidden = true; showError('mem-error', '');
  }
  $('mem-cancel').addEventListener('click', resetForm);

  $('mem-form').addEventListener('submit', function (ev) {
    ev.preventDefault(); showError('mem-error', '');
    var f = ev.target.elements;
    var body = { kind: f.kind.value, title: f.title.value, content: f.content.value, tags: f.tags.value, importance: Number(f.importance.value) };
    var req;
    if (editing === null) {
      body.scope = f.scope.value;
      if (body.scope === 'agent') { body.scope_id = Number(f.agent_id.value); }
      if (body.scope === 'project') { body.scope_id = Number(f.project_id.value); }
      req = A.api('/api/memory', { method: 'POST', body: body });
    } else { req = A.api('/api/memory/' + editing, { method: 'PUT', body: body }); }
    req.then(function () { resetForm(); return load(); }).catch(function (e) { showError('mem-error', errText(e)); });
  });

  $('ret-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target.elements, out = $('ret-result');
    var qs = 'q=' + encodeURIComponent(f.q.value) + (f.agent_id.value ? '&agent_id=' + f.agent_id.value : '') + (f.project_id.value ? '&project_id=' + f.project_id.value : '');
    A.api('/api/memory/retrieve?' + qs).then(function (r) {
      var lines = ['Parole chiave: ' + (r.keywords.join(', ') || '(nessuna)'), 'Voci selezionate: ' + r.entries.length, ''];
      r.entries.forEach(function (e) { lines.push('#' + e.id + ' [' + e.scope + '/' + e.kind + '] ' + e.title + '  (punteggio ' + e.score + ', importanza ' + e.importance + ')'); });
      out.textContent = lines.join('\n'); out.hidden = false;
    }).catch(function (e) { out.textContent = errText(e); out.hidden = false; });
  });

  A.api('/api/auth/me').then(function (r) {
    me = r.user;
    return Promise.all([A.api('/api/agents'), A.api('/api/memory?limit=1')]);
  }).then(function (res) {
    agents = res[0].agents; kinds = res[1].kinds;
    fillAgents($('f-agent'), false); fillAgents($('m-agent'), false); fillAgents($('r-agent'), false);
    var o = el('option', '(nessuno)'); o.value = ''; $('r-agent').insertBefore(o, $('r-agent').firstChild); $('r-agent').value = '';
    if (me.role !== 'admin') { var opt = $('m-scope').querySelector('option[value="company"]'); opt.disabled = true; $('m-scope').value = 'agent'; }
    updateKindOptions();
    return load();
  }).catch(function (e) {
    if (e.status === 401 || e.status === 403) { location.replace(A.base + '/'); return; }
    showError('page-error', errText(e));
  });
})();
