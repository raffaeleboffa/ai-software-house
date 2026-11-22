(function () {
  'use strict';
  var A = window.AISH;
  var form = document.getElementById('login-form');
  var err = document.getElementById('login-error');
  function goDashboard() { location.replace(A.base + '/dashboard'); }

  // Se la sessione e' gia' valida si va direttamente alla panoramica.
  A.api('/api/auth/me').then(goDashboard).catch(function () { document.querySelector('input[name="login"]').focus(); });

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    err.hidden = true;
    var btn = form.querySelector('button[type="submit"]'); btn.disabled = true;
    A.api('/api/auth/login', { method: 'POST', body: A.formData(form) }).then(goDashboard).catch(function (e) {
      err.textContent = e.message; err.hidden = false; btn.disabled = false;
    });
  });
})();
