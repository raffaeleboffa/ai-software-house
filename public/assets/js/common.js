(function () {
  'use strict';
  var base = document.querySelector('meta[name="app-base"]').content;
  var csrf = null;

  function getCsrf(force) {
    if (csrf && !force) { return Promise.resolve(csrf); }
    return fetch(base + '/api/auth/csrf', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (d) { csrf = d.csrf_token; return csrf; });
  }

  // Chiamata JSON verso l'API interna. In caso di errore lancia Error con status, details, ref.
  function api(path, opts) {
    opts = opts || {};
    var method = opts.method || 'GET';
    var init = { method: method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
    var ready = Promise.resolve();
    if (method !== 'GET') {
      init.headers['Content-Type'] = 'application/json';
      ready = getCsrf().then(function (t) { init.headers['X-CSRF-Token'] = t; });
      if (opts.body !== undefined) { init.body = JSON.stringify(opts.body); }
    }
    return ready.then(function () { return fetch(base + path, init); }).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (data) {
        if (!res.ok) {
          var err = new Error((data && data.error && data.error.message) || ('Errore ' + res.status));
          err.status = res.status;
          err.details = (data && data.error && data.error.details) || {};
          err.ref = data && data.error && data.error.ref;
          throw err;
        }
        if (data && data.csrf_token) { csrf = data.csrf_token; }
        return data;
      });
    });
  }

  function formData(form) {
    var out = {};
    new FormData(form).forEach(function (v, k) { out[k] = v; });
    return out;
  }

  window.AISH = { base: base, api: api, formData: formData };
})();
