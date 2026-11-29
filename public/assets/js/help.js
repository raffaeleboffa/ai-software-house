(function () {
  'use strict';
  var A = window.AISH;
  // Pagina statica (nessuna chiamata dati): basta verificare la sessione, come nelle altre pagine.
  A.api('/api/auth/me').catch(function (e) {
    if (e.status === 401 || e.status === 403) { location.replace(A.base + '/'); }
  });
})();