# Piano di sviluppo

Ogni fase e' chiusa solo con report e verifica reale (lint + test eseguiti).

1. **Fondamenta** - ambiente, MySQL, auth, logging, migrazioni. *Scritta, da verificare.*
2. **Provider AI** - NVIDIA provider, API key cifrate, modelli, Rate Limiter, coda, retry, monitor. *Scritta, da verificare.*
3. **Agenti** - Agent Manager, ruoli e prompt, memoria, esecuzione. *Scritta, da verificare.*
4. **Orchestrazione** - Task Engine, DAG, worker con heartbeat, comunicazioni, eventi. *Scritta, da verificare.*
5. **Workspace** - File Manager, staging, patch, versionamento e diff interni (niente Git), visualizzatore/editor semplice (niente Monaco: zero dipendenze esterne). *Scritta, da verificare.* (checkpoint e chunk: Fase 6)
6. **Recupero + Context Manager** - troncature, continuazioni, budget token.
7. **Dashboard** - Overview, Agents, Projects, Tasks, Communications, API Monitor, Workspace, Settings.
8. **QA e sicurezza** - sandbox Docker, PHPUnit, code review, analisi vulnerabilita'.
9. **Integrazione** - workflow end-to-end reale, ottimizzazione, documentazione finale.
