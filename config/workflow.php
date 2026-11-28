<?php
declare(strict_types=1);

/** Workflow "standard" a 12 fasi, parametri del motore e testi dei task iniziali. */
return [
    'phases' => [
        'reception' => 'Ricezione', 'analysis' => 'Analisi', 'architecture' => 'Progettazione', 'planning' => 'Pianificazione',
        'design' => 'Design', 'development' => 'Sviluppo', 'review' => 'Revisione', 'testing' => 'Testing',
        'security' => 'Sicurezza', 'fixes' => 'Correzioni', 'validation' => 'Validazione', 'delivery' => 'Consegna',
    ],
    // Fasi che il piano del PM puo' contenere.
    'plan_phases' => ['design', 'development', 'review', 'testing', 'security', 'fixes', 'validation', 'delivery'],
    // Fasi che, se assenti dal piano, richiedono una motivazione registrata (non si saltano senza motivo).
    'required_phases' => ['design', 'development', 'review', 'testing', 'security'],

    'task_max_attempts' => 3,
    'max_review_rounds' => 3,
    'dependency_context_chars' => 6000,
    'dependency_excerpt_chars' => 2500,
    // [per task da cui si dipende, totale] in caratteri. Revisioni e test devono vedere il codice per intero.
    'context_by_phase' => [
        'planning' => [5000, 11000], 'design' => [5000, 12000], 'development' => [6000, 16000], 'review' => [14000, 28000], 'fixes' => [12000, 24000], 'testing' => [10000, 24000],
        'security' => [14000, 28000], 'validation' => [8000, 20000], 'delivery' => [8000, 20000],
    ],
    // Giri di lettura del workspace (READ/LIST/SEARCH) che un agente puo' fare prima di consegnare.
    'max_tool_rounds' => 3,
    'agent_busy_retry_seconds' => 8,
    // Il battito dei worker arriva anche durante le attese del modello (ogni ~15 s): bastano soglie brevi.
    'worker_dead_after_seconds' => 120,
    'task_orphan_after_seconds' => 300,
    // Risposte troncate dal limite di output: continuazioni automatiche prima di bloccare il task.
    'max_continuations' => 3,
    // Riavvio automatico dei worker: massimo di riavvii nell'ultima ora prima di fermarsi e avvisare.
    'max_restarts_per_hour' => 6,

    'bootstrap' => [
        'analysis' => [
            'role' => 'business_analyst', 'priority' => 2, 'title' => 'Analisi dei requisiti',
            'description' => "Analizza la richiesta dell'utente. Produci obiettivi, requisiti funzionali (RF-n) e non funzionali (RNF-n), vincoli, criteri di accettazione verificabili e domande aperte. Non inventare requisiti non deducibili dalla richiesta: segnalali come domande aperte.",
        ],
        'architecture' => [
            'role' => 'software_architect', 'priority' => 2, 'title' => "Progettazione dell'architettura",
            'description' => "Partendo dall'analisi dei requisiti, definisci architettura, moduli e responsabilita', modello dati, contratti/API, rischi tecnici e ordine di implementazione. Rispetta lo stack: PHP 8.2+, MySQL/MariaDB con PDO, HTML5/CSS3/JavaScript ES6+ senza framework.",
        ],
        'planning' => [
            'role' => 'project_manager', 'priority' => 1, 'title' => 'Pianificazione e suddivisione in task',
            'description' => "Sulla base di analisi e architettura, suddividi il progetto in task assegnati ai ruoli competenti, con dipendenze esplicite. Rispondi SOLO con il piano nel formato JSON indicato.",
        ],
    ],
    'delivery_task' => [
        'role' => 'project_manager', 'priority' => 1, 'phase' => 'delivery', 'title' => 'Validazione dei criteri di accettazione e consegna',
        'description' => "Verifica, uno per uno, i criteri di accettazione rispetto ai risultati dei task precedenti. Elenca: funzionalita' completate, test eseguiti (solo quelli realmente eseguiti), problemi ancora aperti, stato finale e prossimi passi. Non dichiarare completato cio' che non e' verificato.",
    ],
    'plan_format' => <<<'TXT'
Formato di risposta OBBLIGATORIO: un unico oggetto JSON (puoi racchiuderlo in un blocco ```json), senza altro testo fuori dal blocco.
{
  "summary": "riassunto del piano in 2-4 frasi",
  "skipped_phases": [ {"phase": "design", "reason": "motivo concreto"} ],
  "tasks": [
    {
      "key": "t1",
      "title": "titolo breve",
      "description": "cosa deve produrre l'agente e come verra' verificato",
      "role": "<slug del ruolo>",
      "phase": "<una tra: design, development, review, testing, security, fixes, validation, delivery>",
      "priority": 4,
      "depends_on": ["chiavi di altri task"],
      "needs_approval": false
    }
  ]
}
Il JSON deve essere VALIDO e COMPATTO: nessun commento, nessuna virgola finale, nessun testo prima o dopo, a capo e virgolette dentro le stringhe sempre con escape (\n e \"), ogni descrizione sotto i 400 caratteri.
Regole: massimo 40 task; "key" unica (lettere minuscole, numeri, - e _); "depends_on" solo chiavi esistenti e senza cicli; priorita' da 1 (massima) a 6; le fasi design, development, review, testing e security devono comparire oppure essere elencate in "skipped_phases" con una motivazione; ogni task di fase "review" deve dipendere dai task di sviluppo che revisiona; usa "needs_approval": true solo per risultati che l'utente deve approvare a mano.
TXT,
    // Richieste di modifica su un progetto esistente (anche concluso): task NUOVI che possono dipendere da task esistenti con "#N".
    'change_format' => <<<'TXT'
Se ti manca un'informazione INDISPENSABILE rispondi SOLO con UNA domanda in testo semplice (senza JSON). Altrimenti rispondi SOLO con un oggetto JSON (anche in un blocco ```json):
{
  "summary": "cosa cambia e perche', in 1-3 frasi",
  "tasks": [
    { "key": "c1", "title": "titolo breve", "description": "cosa fare e come verificarlo (max 400 caratteri)", "role": "<slug del ruolo>",
      "phase": "<una tra: design, development, review, testing, security, fixes, validation, delivery>", "priority": 3,
      "depends_on": ["#12", "c2"], "needs_approval": false }
  ]
}
Regole: crea SOLO i task necessari alla richiesta (di norma da 1 a 6); le correzioni usano la fase "fixes", le nuove funzioni "development"; dopo modifiche al codice aggiungi una "review" (che dipende dal task che modifica il codice) e, se serve, un "testing". Per dipendere da un task GIA' ESISTENTE scrivi "#N" con il suo numero (es. "#12"); per dipendere da un altro task nuovo usa la sua "key". Nessun commento, nessuna virgola finale, a capo e virgolette nelle stringhe con escape.
TXT,
    'review_format' => <<<'TXT'
La PRIMA riga della risposta deve essere esattamente `ESITO: APPROVATO` oppure `ESITO: MODIFICHE RICHIESTE`.
Poi usa SEMPRE queste sezioni, con questi titoli: `### Rilievi bloccanti`, `### Rilievi importanti`, `### Rilievi minori`, `### Punti aperti` (scrivi "Nessuno." se vuota), ogni rilievo come elenco numerato con riferimento preciso (file:riga o metodo).
Regole sull'esito:
- Un rilievo e' BLOCCANTE solo se: (a) rompe il funzionamento o un criterio di accettazione, (b) e' una vulnerabilita' di sicurezza, (c) e' una violazione grave di accessibilita'/standard che rende il prodotto inutilizzabile (es. contenuto non raggiungibile da tastiera). Suggerimenti di stile, ottimizzazioni, best practice facoltative, preferenze personali, copyright/licenza, hint di rete e simili NON sono mai bloccanti: sono "importanti" o "minori".
- Dai `ESITO: MODIFICHE RICHIESTE` SOLO se esiste almeno un rilievo bloccante. Se ci sono solo rilievi importanti o minori l'esito e' `ESITO: APPROVATO` (i rilievi restano scritti come riserve).
- Se ricevi i rilievi di una revisione precedente: verifica SOLO che quelli bloccanti siano stati risolti. Non rifiutare per questioni nuove non bloccanti; segnala un nuovo bloccante solo se e' un difetto reale.
- Sii sintetico: al massimo 25 rilievi in totale, i piu' importanti per primi; niente riscritture del codice.
TXT,
];
