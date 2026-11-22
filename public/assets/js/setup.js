(function () {
  'use strict';
  var A = window.AISH;
  var list = document.getElementById('requirements');
  var form = document.getElementById('setup-form');
  var errBox = document.getElementById('form-error');
  var note = document.getElementById('state-note');
  var btn = document.getElementById('setup-btn');

  function showError(msg) { errBox.textContent = msg; errBox.hidden = !msg; }
  function mode() { return form.elements.mode.value; }

  function applyMode() {
    var connect = mode() === 'connect';
    document.getElementById('admin-section').hidden = connect;
    document.getElementById('key-section').hidden = !connect;
    document.getElementById('db-hint').textContent = connect ? 'Usa gli stessi dati del database che contiene già i tuoi progetti.' : 'Se il database non esiste viene creato.';
    btn.textContent = connect ? 'Collega e vai al login' : 'Installa';
    showError('');
  }
  Array.prototype.forEach.call(form.elements.mode, function (r) { r.addEventListener('change', applyMode); });

  function renderRequirements(items) {
    list.textContent = '';
    items.forEach(function (r) {
      var li = document.createElement('li');
      li.className = 'check ' + (r.ok ? 'ok' : 'fail');
      var st = document.createElement('span'); st.className = 'state'; st.textContent = r.ok ? 'Ok' : 'Mancante';
      var tx = document.createElement('span'); tx.textContent = r.label;
      var sm = document.createElement('small'); sm.textContent = r.detail; tx.appendChild(sm);
      li.appendChild(st); li.appendChild(tx); list.appendChild(li);
    });
  }

  A.api('/api/setup/status').then(function (s) {
    if (s.installed) { location.replace(A.base + '/'); return; }
    renderRequirements(s.requirements);
    var allOk = s.requirements.every(function (r) { return r.ok; });
    if (s.state === 'unreachable') {
      note.textContent = 'Il database configurato non risponde: ' + (s.db_error || '') + '\nSe MySQL è spento, avvialo da XAMPP e ricarica. Altrimenti correggi i dati qui sotto.';
      note.hidden = false;
      form.elements.mode.value = 'connect';
    }
    form.hidden = false;
    applyMode();
    if (!s.local || !allOk) {
      showError(!s.local ? 'L\'installazione si può fare solo da questo computer, aprendo http://localhost/…' : 'Risolvi i requisiti mancanti, poi ricarica la pagina.');
      Array.prototype.forEach.call(form.elements, function (el) { el.disabled = true; });
    }
  }).catch(function (e) {
    list.textContent = '';
    var li = document.createElement('li'); li.className = 'check fail';
    li.textContent = 'Impossibile leggere lo stato: ' + e.message;
    list.appendChild(li);
  });

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    showError('');
    Array.prototype.forEach.call(form.elements, function (el) { if (el.removeAttribute) { el.removeAttribute('aria-invalid'); } });
    var data = A.formData(form);
    var connect = mode() === 'connect';
    delete data.mode;
    if (!connect) {
      if (data.admin_password !== data.admin_password2) {
        form.elements.admin_password2.setAttribute('aria-invalid', 'true');
        showError('Le due password non coincidono.');
        return;
      }
    } else { delete data.admin_username; delete data.admin_email; delete data.admin_password; }
    delete data.admin_password2;
    var label = btn.textContent;
    btn.disabled = true; btn.textContent = connect ? 'Collegamento in corso…' : 'Installazione in corso…';
    A.api(connect ? '/api/setup/connect' : '/api/setup/install', { method: 'POST', body: data }).then(function () {
      location.assign(A.base + '/');
    }).catch(function (e) {
      var lines = [e.message];
      Object.keys(e.details || {}).forEach(function (k) {
        if (typeof e.details[k] === 'string') {
          lines.push(e.details[k]);
          if (form.elements[k]) { form.elements[k].setAttribute('aria-invalid', 'true'); }
        }
      });
      if (e.ref) { lines.push('Riferimento log: ' + e.ref); }
      showError(lines.join('\n'));
      btn.disabled = false; btn.textContent = label;
    });
  });
})();
