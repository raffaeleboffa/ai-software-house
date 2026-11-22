(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var meta = null;
  var me = null;
  var current = null; // null = nuovo agente, altrimenti id

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function showError(id, msg) { var b = $(id); b.textContent = msg || ''; b.hidden = !msg; }
  function errText(e) {
    var lines = [e.message];
    Object.keys(e.details || {}).forEach(function (k) { if (typeof e.details[k] === 'string') { lines.push(k + ': ' + e.details[k]); } });
    if (e.ref) { lines.push('Riferimento log: ' + e.ref); }
    return lines.join('\n');
  }
  function fmt(n) { return n === null || n === undefined ? '-' : Number(n).toLocaleString('it-IT'); }
  var STATUS = { idle: 'Libero', working: 'Al lavoro', waiting: 'In attesa', blocked: 'Bloccato', error: 'Errore', offline: 'Offline' };

  function fillSelect(sel, items, valueKey, labelKey, emptyLabel) {
    sel.textContent = '';
    if (emptyLabel !== undefined) { var o0 = el('option', emptyLabel); o0.value = ''; sel.appendChild(o0); }
    items.forEach(function (i) { var o = el('option', i[labelKey]); o.value = i[valueKey]; sel.appendChild(o); });
  }

  // ---------- Elenco ----------
  function loadList() {
    return A.api('/api/agents').then(function (d) {
      var tb = $('agents').tBodies[0]; tb.textContent = '';
      $('seed').hidden = me.role !== 'admin';
      $('new-agent').hidden = me.role !== 'admin';
      $('x-agents').href = A.base + '/api/export/agents'; $('x-agents').hidden = me.role !== 'admin';
      $('list-info').textContent = d.agents.length ? d.agents.length + ' agenti.' : 'Nessun agente: premi «Aggiungi agenti predefiniti» per creare i 13 ruoli della software house.';
      d.agents.forEach(function (a) {
        var tr = document.createElement('tr');
        var tdN = document.createElement('td');
        tdN.appendChild(el('strong', a.name)); tdN.appendChild(el('small', a.role_name, 'block-small'));
        tr.appendChild(tdN);
        var tdS = document.createElement('td');
        var status = Number(a.is_active) === 1 ? a.status : 'offline';
        tdS.appendChild(el('span', STATUS[status] || status, 'badge ' + status));
        tr.appendChild(tdS);
        tr.appendChild(el('td', a.model_id || ('auto (' + a.preferred_purpose + ')')));
        tr.appendChild(el('td', a.last_activity_at || '-'));
        tr.appendChild(el('td', fmt(a.runs)));
        tr.appendChild(el('td', fmt(a.tokens_in) + ' / ' + fmt(a.tokens_out)));
        var tdB = document.createElement('td');
        var b = el('button', 'Apri', 'secondary'); b.type = 'button'; b.onclick = function () { openAgent(a.id); };
        tdB.appendChild(b); tr.appendChild(tdB); tb.appendChild(tr);
      });
    });
  }

  // ---------- Dettaglio ----------
  function renderPerms(selected, locked) {
    var box = $('perms'); box.textContent = '';
    Object.keys(meta.permissions).forEach(function (k) {
      var lab = document.createElement('label');
      var cb = document.createElement('input'); cb.type = 'checkbox'; cb.value = k; cb.checked = selected.indexOf(k) !== -1; cb.disabled = locked;
      lab.appendChild(cb); lab.appendChild(document.createTextNode(' ' + meta.permissions[k]));
      box.appendChild(lab);
    });
  }
  function selectedPerms() { return Array.prototype.map.call($('perms').querySelectorAll('input:checked'), function (c) { return c.value; }); }

  function setForm(a) {
    var f = $('agent-form'), c = a.config || {};
    f.elements.name.value = a.name || '';
    f.elements.description.value = a.description || '';
    f.elements.system_prompt.value = a.system_prompt || '';
    f.elements.competencies.value = (a.competencies || []).join(', ');
    f.elements.model_row_id.value = c.model_row_id === null || c.model_row_id === undefined ? '' : c.model_row_id;
    f.elements.preferred_purpose.value = c.preferred_purpose || 'general';
    f.elements.temperature.value = c.temperature !== undefined ? c.temperature : 0.3;
    f.elements.max_output_tokens.value = c.max_output_tokens !== undefined ? c.max_output_tokens : 2048;
    f.elements.token_budget_task.value = c.token_budget_task === null || c.token_budget_task === undefined ? '' : c.token_budget_task;
    f.elements.memory_top_k.value = c.memory_top_k !== undefined ? c.memory_top_k : 6;
    f.elements.memory_char_budget.value = c.memory_char_budget !== undefined ? c.memory_char_budget : 2500;
    $('active-box').checked = a.is_active === undefined ? true : Number(a.is_active) === 1;
    renderPerms(a.permissions || [], false);
    Array.prototype.forEach.call(f.elements, function (x) { if (x.type !== 'submit') { x.disabled = me.role !== 'admin'; } });
    $('save-btn').hidden = me.role !== 'admin';
  }

  function openAgent(id) {
    showError('form-error', ''); $('run-result').hidden = true;
    return A.api('/api/agents/' + id).then(function (d) {
      current = id; var a = d.agent;
      $('detail').hidden = false; $('detail-title').textContent = a.name + ' · ' + a.role_name;
      $('role-wrap').hidden = true; $('run-panel').hidden = false;
      setForm(a); renderActivity(a.activity);
      $('detail').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }).catch(function (e) { showError('page-error', errText(e)); });
  }

  function openNew() {
    current = null; showError('form-error', ''); $('run-result').hidden = true;
    $('detail').hidden = false; $('detail-title').textContent = 'Nuovo agente';
    $('role-wrap').hidden = false; $('run-panel').hidden = true;
    $('activity').textContent = '';
    applyRole();
    $('detail').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  function applyRole() {
    var rid = Number($('role-select').value);
    var r = meta.roles.filter(function (x) { return Number(x.id) === rid; })[0];
    if (!r) { return; }
    setForm({ name: '', description: r.description, system_prompt: r.default_prompt, competencies: r.default_competencies, permissions: r.default_permissions,
      config: { preferred_purpose: r.default_purpose, temperature: r.default_temperature, max_output_tokens: r.default_max_output, memory_top_k: 6, memory_char_budget: 2500 } });
  }

  function renderActivity(list) {
    var ul = $('activity'); ul.textContent = '';
    if (!list.length) { ul.appendChild(el('li', 'Nessuna attività registrata.', 'check pending')); return; }
    list.forEach(function (x) {
      var li = el('li', null, 'act');
      var d = el('div', x.created_at + ' UTC'); d.appendChild(el('small', x.event_type, 'block-small'));
      var t = x.message + (x.input_tokens !== null && x.input_tokens !== undefined ? ' (token ' + fmt(x.input_tokens) + '/' + fmt(x.output_tokens) + ')' : '');
      li.appendChild(d); li.appendChild(el('div', t)); ul.appendChild(li);
    });
  }

  // ---------- Salvataggio ----------
  $('role-select').addEventListener('change', applyRole);
  $('agent-form').addEventListener('submit', function (ev) {
    ev.preventDefault(); showError('form-error', '');
    var f = ev.target;
    var num = function (n) { var v = f.elements[n].value; return v === '' ? null : Number(v); };
    var body = {
      name: f.elements.name.value, description: f.elements.description.value, system_prompt: f.elements.system_prompt.value,
      competencies: f.elements.competencies.value.split(',').map(function (s) { return s.trim(); }).filter(Boolean),
      permissions: selectedPerms(),
      config: { model_row_id: num('model_row_id'), preferred_purpose: f.elements.preferred_purpose.value, temperature: num('temperature'),
        max_output_tokens: num('max_output_tokens'), token_budget_task: num('token_budget_task'), memory_top_k: num('memory_top_k'), memory_char_budget: num('memory_char_budget') }
    };
    var btn = $('save-btn'); btn.disabled = true;
    var req;
    if (current === null) { body.role_id = Number($('role-select').value); req = A.api('/api/agents', { method: 'POST', body: body }); }
    else { body.is_active = $('active-box').checked; req = A.api('/api/agents/' + current, { method: 'PUT', body: body }); }
    req.then(function (r) { return loadList().then(function () { return openAgent(current === null ? r.id : current); }); })
      .catch(function (e) { showError('form-error', errText(e)); }).then(function () { btn.disabled = false; });
  });

  // ---------- Anteprima ed esecuzione ----------
  $('preview-btn').addEventListener('click', function () {
    var msg = $('run-form').elements.message.value;
    A.api('/api/agents/' + current + '/preview?message=' + encodeURIComponent(msg)).then(function (p) {
      var lines = ['Modello: ' + (p.model || 'nessun modello attivo'), 'Token di input stimati: ' + fmt(p.estimated_input_tokens) + ' | output massimo: ' + fmt(p.max_output_tokens) +
        (p.token_budget_task ? ' | budget task: ' + fmt(p.token_budget_task) : ''),
        'Memoria inclusa: ' + (p.memory.length ? p.memory.map(function (m) { return '#' + m.id + ' ' + m.title; }).join('; ') : 'nessuna'), '', '--- PROMPT DI SISTEMA ---', p.system_prompt];
      var out = $('run-result'); out.textContent = lines.join('\n'); out.hidden = false;
    }).catch(function (e) { var out = $('run-result'); out.textContent = errText(e); out.hidden = false; });
  });

  $('run-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var msg = ev.target.elements.message.value;
    var out = $('run-result'); out.hidden = true;
    var btn = $('run-btn'); btn.disabled = true; btn.textContent = 'Esecuzione in corso…';
    A.api('/api/agents/' + current + '/run', { method: 'POST', body: { message: msg } }).then(function (r) {
      var q = r.request;
      var lines = ['Richiesta #' + q.id + ' - ' + q.status + (q.completion_status ? ' (' + q.completion_status + ')' : '') + ' | modello: ' + r.model,
        'Tentativi: ' + q.attempts + ' | attesa: ' + q.wait_ms + ' ms | durata: ' + fmt(q.exec_ms) + ' ms | token: ' + fmt(q.input_tokens) + ' in / ' + fmt(q.output_tokens) + ' out',
        'Memoria usata: ' + (r.memory_used.length ? r.memory_used.map(function (m) { return '#' + m.id + ' ' + m.title; }).join('; ') : 'nessuna')];
      if (q.completion_status === 'OUTPUT_LIMIT_REACHED') { lines.push('ATTENZIONE: risposta troncata dal limite di output. Aumenta "Output massimo" o suddividi la richiesta.'); }
      if (q.error_code) { lines.push('Errore: ' + q.error_code + ' - ' + q.error_message); }
      if (q.text) { lines.push('', q.text); }
      out.textContent = lines.join('\n'); out.hidden = false;
    }).catch(function (e) { out.textContent = errText(e); out.hidden = false; })
      .then(function () { btn.disabled = false; btn.textContent = 'Esegui'; return Promise.all([loadList(), current !== null ? A.api('/api/agents/' + current + '/activity').then(function (d) { renderActivity(d.activity); }) : null]); })
      .catch(function () { /* l'aggiornamento della tabella non deve nascondere il risultato */ });
  });

  $('seed').addEventListener('click', function () {
    var b = $('seed'); b.disabled = true;
    A.api('/api/agents/seed-defaults', { method: 'POST', body: {} }).then(function (r) {
      return loadList().then(function () { $('list-info').textContent = 'Aggiunti ' + r.agents_added + ' agenti e ' + r.roles_added + ' ruoli. ' + $('list-info').textContent; });
    }).catch(function (e) { showError('page-error', errText(e)); }).then(function () { b.disabled = false; });
  });
  $('new-agent').addEventListener('click', openNew);

  // ---------- Avvio ----------
  A.api('/api/auth/me').then(function (r) {
    me = r.user;
    return A.api('/api/agents/meta');
  }).then(function (m) {
    meta = m;
    fillSelect($('role-select'), m.roles, 'id', 'name');
    fillSelect($('model-select'), m.models, 'id', 'model_id', 'Automatico (in base allo scopo)');
    fillSelect($('purpose-select'), m.purposes.map(function (p) { return { v: p, l: p }; }), 'v', 'l');
    return loadList();
  }).catch(function (e) {
    if (e.status === 401 || e.status === 403) { location.replace(A.base + '/'); return; }
    showError('page-error', errText(e));
  });
})();
