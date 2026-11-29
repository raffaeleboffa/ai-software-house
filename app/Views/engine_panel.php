<section class="block" aria-labelledby="eng-title">
  <h2 id="eng-title">Motore</h2>
  <div class="callout"><strong>Cos'è un worker?</strong> È il "motore" che fa davvero lavorare gli agenti: senza almeno un worker attivo (o senza il motore nel browser), i task restano "Pronti" ma nessuno li esegue, anche se il piano è già approvato.</div>
  <p class="hint">I task vengono eseguiti da worker. Puoi avviarli in background (continuano anche se chiudi la pagina) oppure far girare il motore da questa pagina (si ferma quando la chiudi).</p>
  <p id="eng-status" class="hint" aria-live="polite">Caricamento…</p>
  <p id="eng-auto" class="hint"></p>
  <p id="eng-warn" class="error" role="alert" hidden></p>
  <div class="row">
    <label class="inline">Worker <select id="eng-count" aria-label="Numero di worker"><option>1</option><option>2</option><option>3</option></select></label>
    <button type="button" id="eng-start" class="secondary">Avvia worker in background</button>
    <button type="button" id="eng-stop" class="secondary">Ferma i worker</button>
    <label class="inline"><input type="checkbox" id="eng-browser"> Esegui dal browser</label>
  </div>
  <div class="row">
    <label class="inline">Riavvio automatico
      <select id="eng-desired" aria-describedby="eng-desired-hint"><option value="0">Disattivato</option><option value="1">Mantieni 1 worker</option><option value="2">Mantieni 2 worker</option><option value="3">Mantieni 3 worker</option></select></label>
    <button type="button" id="eng-cleanup" class="secondary">Rimuovi dall'elenco i worker fermati</button>
  </div>
  <p id="eng-desired-hint" class="hint">Con il riavvio automatico, se un worker si ferma (errore, riavvio del PC, 6 ore di attività) viene rimpiazzato finché ci sono task da eseguire. «Ferma i worker» lo disattiva.</p>
  <div class="tablewrap"><table id="eng-workers"><thead><tr><th>Worker</th><th>Stato</th><th>Task in corso</th><th>Completati</th><th>Ultimo segnale</th><th></th></tr></thead><tbody></tbody></table></div>
</section>