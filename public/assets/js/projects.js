(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var lastEvent = 0, isAdmin = false;
  var PHASE = { reception: 'Ricezione', analysis: 'Analisi', architecture: 'Progettazione', planning: 'Pianificazione', design: 'Design', development: 'Sviluppo', review: 'Revisione', testing: 'Testing', security: 'Sicurezza', fixes: 'Correzioni', validation: 'Validazione', delivery: 'Consegna' };
  var STATUS = { PLANNING: 'In pianificazione', AWAITING_APPROVAL: 'Attende approvazione', RUNNING: 'In esecuzione', PAUSED: 'In pausa', COMPLETED: 'Completato', CANCELLED: 'Annullato' };

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function showError(id, msg) { var b = $(id); b.textContent = msg || ''; b.hidden = !msg; }
  function errText(e) {
    var lines = [e.message];
    Object.keys(e.details || {}).forEach(function (k) { if (typeof e.details[k] === 'string') { lines.push(k + ': ' + e.details[k]); } });
    if (e.ref) { lines.push('Riferimento log: ' + e.ref); }
    return lines.join('\n');
  }

  function loadProjects() {
    return A.api('/api/projects').then(function (d) {
      var tb = $('projects').tBodies[0]; tb.textContent = '';
      if (!d.projects.length) { var tr0 = document.createElement('tr'); var td0 = el('td', 'Nessun progetto ancora.'); td0.colSpan = 6; tr0.appendChild(td0); tb.appendChild(tr0); }
      d.projects.forEach(function (p) {
        var tr = document.createElement('tr');
        tr.appendChild(el('td', p.name));
        var tdS = document.createElement('td'); tdS.appendChild(el('span', STATUS[p.status] || p.status, 'badge ' + p.status.toLowerCase())); tr.appendChild(tdS);
        tr.appendChild(el('td', PHASE[p.phase] || p.phase));
        var total = Number(p.tasks_total), done = Number(p.tasks_done);
        var tdP = document.createElement('td'); var bar = el('div', null, 'bar'); var span = document.createElement('span'); span.style.width = (total ? Math.round(done / total * 100) : 0) + '%'; bar.appendChild(span);
        tdP.appendChild(bar); tdP.appendChild(el('small', done + ' / ' + total + ' task', 'block-small')); tr.appendChild(tdP);
        tr.appendChild(el('td', Number(p.tasks_attention) ? p.tasks_attention + ' da controllare' : '-'));
        var tdB = document.createElement('td'); var a = el('a', 'Apri', 'linkbtn'); a.href = A.base + '/projects/' + p.id; tdB.appendChild(a);
        if (isAdmin) {
          var del = el('button', 'Elimina', 'secondary'); del.type = 'button'; del.setAttribute('aria-label', 'Elimina il progetto ' + p.name);
          del.onclick = function () {
            if (!confirm('Eliminare definitivamente il progetto «' + p.name + '» con i suoi ' + p.tasks_total + ' task, risultati e comunicazioni?\nL\'operazione non si può annullare.')) { return; }
            A.api('/api/projects/' + p.id, { method: 'DELETE' }).then(loadProjects).catch(function (e) { showError('page-error', errText(e)); });
          };
          tdB.appendChild(document.createTextNode(' ')); tdB.appendChild(del);
        }
        tr.appendChild(tdB);
        tb.appendChild(tr);
      });
    }).catch(function (e) { showError('page-error', errText(e)); });
  }

  $('project-form').addEventListener('submit', function (ev) {
    ev.preventDefault(); showError('project-error', '');
    var btn = $('project-btn'); btn.disabled = true;
    A.api('/api/projects', { method: 'POST', body: A.formData(ev.target) }).then(function (r) {
      location.assign(A.base + '/projects/' + r.id);
    }).catch(function (e) { showError('project-error', errText(e)); btn.disabled = false; });
  });

  function addEvents(list) {
    var ul = $('events');
    list.forEach(function (x) {
      var li = el('li', null, 'act');
      li.appendChild(el('div', x.created_at.slice(11, 19) + ' UTC · ' + x.event_type));
      li.appendChild(el('div', x.message));
      ul.insertBefore(li, ul.firstChild);
      lastEvent = Math.max(lastEvent, Number(x.id));
    });
    while (ul.children.length > 60) { ul.removeChild(ul.lastChild); }
  }
  function pollEvents() {
    A.api('/api/events?after=' + lastEvent).then(function (d) { if (d.events.length) { addEvents(d.events); loadProjects(); } }).catch(function () {});
  }

  A.api('/api/auth/me').then(function (r) {
    isAdmin = r.user.role === 'admin';
    return A.api('/api/events?limit=30');
  }).then(function (d) {
    addEvents(d.events);
    setInterval(pollEvents, 3000);
    return loadProjects();
  }).catch(function (e) {
    if (e.status === 401 || e.status === 403) { location.replace(A.base + '/'); return; }
    showError('page-error', errText(e));
  });
})();
