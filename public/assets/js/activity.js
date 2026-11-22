(function () {
  'use strict';
  var A = window.AISH;
  var $ = function (id) { return document.getElementById(id); };
  var lastEvent = 0;

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) { n.textContent = text; } if (cls) { n.className = cls; } return n; }
  function project() { return $('f-project').value; }
  function links() {
    var p = project() ? '&project_id=' + project() : '', v = '&visibility=' + $('f-vis').value, b = A.base + '/api/export/';
    $('x-events').href = b + 'events?format=csv' + p; $('x-events-json').href = b + 'events?format=json' + p;
    $('x-comms').href = b + 'messages?format=csv' + p + v; $('x-comms-json').href = b + 'messages?format=json' + p + v;
  }
  links();

  function addEvents(list) {
    var ul = $('events');
    list.forEach(function (x) {
      var li = el('li', null, 'act');
      var d = el('div', x.created_at.slice(5, 19).replace('T', ' ') + ' UTC'); d.appendChild(el('small', x.event_type, 'block-small'));
      li.appendChild(d); li.appendChild(el('div', x.message)); ul.insertBefore(li, ul.firstChild);
      lastEvent = Math.max(lastEvent, Number(x.id));
    });
    while (ul.children.length > 100) { ul.removeChild(ul.lastChild); }
    if (!ul.children.length) { ul.appendChild(el('li', 'Nessun evento.', 'check pending')); }
  }

  function loadEvents(reset) {
    if (reset) { $('events').textContent = ''; lastEvent = 0; }
    var q = '/api/events?' + (reset ? 'limit=60' : 'after=' + lastEvent) + (project() ? '&project_id=' + project() : '');
    return A.api(q).then(function (d) { if (reset && !d.events.length) { addEvents([]); } else { var ph = $('events').querySelector('.pending'); if (ph && d.events.length) { ph.remove(); } addEvents(d.events); } });
  }

  function loadComms() {
    var q = '/api/messages?limit=40&visibility=' + $('f-vis').value + (project() ? '&project_id=' + project() : '');
    return A.api(q).then(function (d) {
      var ul = $('comms'); ul.textContent = '';
      if (!d.messages.length) { ul.appendChild(el('li', 'Nessuna comunicazione.', 'check pending')); return; }
      d.messages.slice().reverse().forEach(function (m) {
        var li = el('li', null, 'msg' + (m.sender_type === 'user' ? ' me' : ''));
        var who = m.sender_type === 'user' ? 'Tu' : (m.sender_name || 'Sistema');
        var to = m.recipient_name ? ' → ' + m.recipient_name : (m.recipient_type === 'user' ? ' → Tu' : '');
        var head = el('div'); head.appendChild(el('strong', who + to));
        head.appendChild(el('small', m.message_type + (m.project_name ? ' · ' + m.project_name : '') + (m.task_number ? ' · task #' + m.task_number : '') + ' · ' + m.created_at.slice(11, 19), 'block-small'));
        li.appendChild(head); li.appendChild(el('div', m.content.length > 700 ? m.content.slice(0, 700) + '…' : m.content, 'body')); ul.appendChild(li);
      });
    });
  }

  function fail(e) {
    if (e.status === 401 || e.status === 403) { location.replace(A.base + '/'); return; }
    var b = $('page-error'); b.textContent = e.message; b.hidden = false;
  }

  $('f-project').addEventListener('change', function () { links(); loadEvents(true).then(loadComms).catch(fail); });
  $('f-vis').addEventListener('change', function () { links(); loadComms().catch(fail); });

  A.api('/api/projects').then(function (d) {
    d.projects.forEach(function (p) { var o = el('option', p.name); o.value = p.id; $('f-project').appendChild(o); });
    return loadEvents(true);
  }).then(loadComms).then(function () {
    setInterval(function () { loadEvents(false).then(loadComms).catch(function () {}); }, 4000);
  }).catch(fail);
})();
