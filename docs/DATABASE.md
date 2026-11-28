# Database

Migrazioni in `database/migrations/NNN_nome.sql`, immutabili dopo l'applicazione (checksum). MySQL 8, InnoDB, utf8mb4, orari in UTC.

## Fase 1 (migrazione 001)
`users`, `user_settings`, `login_attempts`, `system_settings`, `system_logs`.
`system_logs.project_id/task_id/agent_id` non hanno FK per scelta: i log sopravvivono alla cancellazione delle entita'.

## Pianificate
Fase 2: `api_providers`, `provider_models`, `provider_credentials`, `ai_requests`, `ai_request_attempts`, `ai_usage`, `rate_limit_events`, `provider_errors`.
Fase 3: `agents`, `agent_roles`, `agent_configurations`, `agent_memories`, `agent_permissions`, `memories`.
Fase 4: `projects`, `tasks`, `task_dependencies`, `task_attempts`, `agent_messages`, `worker_status`, `system_events`.
Fase 5-6: `workspace_files`, `file_versions`, `file_chunks`, `file_checkpoints`.
Fase 8: `tests`, `test_runs`, `code_reviews`, `bug_reports`.

Pulizia: `login_attempts` > 24 h eliminati in modo opportunistico; retention di `system_logs` da definire con un job di manutenzione.

## Fase 2 (migrazione 002)
`api_providers` (limiti e retry configurabili; riga iniziale NVIDIA), `provider_credentials` (chiave cifrata, limite RPM proprio, cooldown), `provider_models`, `ai_requests` (coda: priorità, stato, tentativi, token stimati/reali, risultato, `completion_status`), `ai_request_attempts`, `ai_usage`, `rate_limit_slots` (uno per slot concesso), `rate_limit_events`.
Scelta: non esiste `provider_errors`; gli errori sono in `ai_request_attempts` (per tentativo) e `ai_requests` (esito finale), senza duplicazioni.
`agent_id`, `project_id`, `task_id` sono senza FK finché le tabelle non esistono (Fase 3-4).

## Fase 3 (migrazione 003)
`agent_roles` (valori predefiniti per ruolo), `agents`, `agent_configurations` (1:1), `agent_permissions` (solo permessi concessi), `agent_activity` (storico), `memory_entries` (ambiti agent/project/company), `memory_relationships`.
Scelta: non esistono `agent_memories`, `memories` e `memory_entries` separate come nel prompt master: un'unica tabella con `scope` evita duplicazioni.
Aggiunte le chiavi esterne `ai_requests.agent_id` e `ai_usage.agent_id` verso `agents` (ON DELETE SET NULL).

## Fase 4 (migrazione 004)
`projects`, `tasks` (10 stati, priorità, tentativi, retry), `task_dependencies` (DAG), `task_attempts`, `task_results`, `task_logs`, `agent_messages` (comunicazioni, `visibility` utente/interno), `system_events` (cursore per le pagine), `worker_status` (heartbeat).
Scelte rispetto al prompt master: niente `project_requirements`/`project_decisions`/`project_members` (requisiti e decisioni sono memoria di progetto; i membri derivano dai task) e niente `agent_conversations`/`message_recipients` (un messaggio ha un solo destinatario; il raggruppamento è per progetto/task).
Aggiunte le chiavi esterne verso `projects`/`tasks` su `ai_requests`, `ai_usage`, `agent_activity` e `agents.current_task_id` (ON DELETE SET NULL).

## Fase 5 (migrazione 008)
`workspace_files` (un record per percorso; unicità senza distinzione di maiuscole come su Windows), `file_versions` (contenuto completo di ogni versione, operazione, autore agente/utente, task), `file_operations` (registro, anche dei rifiuti). I file reali stanno su disco in `workspace/project-N/source`; il database è la fonte per cronologia, confronto e ripristino.
Scelte rispetto al prompt master: niente `file_chunks`/`file_checkpoints` (Fase 6) e versionamento interno al posto di Git.
Permessi `workspace.write` concessi a Analista, Architect e Designer.

## 0.9 (migrazione 009)
`project_proposals` (richiesta, riassunto, piano JSON normalizzato, stato PENDING/APPROVED/REJECTED, chi ha creato/deciso e quando).
