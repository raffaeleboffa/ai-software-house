-- Fase 4: progetti, task (DAG), tentativi e risultati, comunicazioni, eventi, worker.
-- Compatibile MySQL 8 / MariaDB.

CREATE TABLE projects (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name           VARCHAR(120) NOT NULL,
    brief          MEDIUMTEXT   NOT NULL,
    status         ENUM('PLANNING','AWAITING_APPROVAL','RUNNING','PAUSED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'PLANNING',
    paused_from    VARCHAR(24)  NULL,
    phase          VARCHAR(24)  NOT NULL DEFAULT 'reception',
    plan_summary   TEXT         NULL,
    workflow       VARCHAR(40)  NOT NULL DEFAULT 'standard',
    owner_user_id  INT UNSIGNED NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    completed_at   DATETIME     NULL,
    PRIMARY KEY (id),
    KEY idx_projects_status (status),
    CONSTRAINT fk_projects_owner FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tasks (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id      INT UNSIGNED NOT NULL,
    parent_task_id  INT UNSIGNED NULL,
    title           VARCHAR(190) NOT NULL,
    description     MEDIUMTEXT   NOT NULL,
    phase           VARCHAR(24)  NOT NULL DEFAULT 'development',
    agent_id        INT UNSIGNED NOT NULL,
    priority        TINYINT UNSIGNED NOT NULL DEFAULT 4,
    status          ENUM('PENDING','READY','QUEUED','RUNNING','WAITING','BLOCKED','REVIEW','FAILED','CANCELLED','COMPLETED') NOT NULL DEFAULT 'PENDING',
    needs_approval  TINYINT(1)   NOT NULL DEFAULT 0,
    attempts        INT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts    INT UNSIGNED NOT NULL DEFAULT 3,
    not_before      DATETIME(3)  NULL,
    locked_by       VARCHAR(80)  NULL,
    locked_at       DATETIME(3)  NULL,
    last_error      VARCHAR(500) NULL,
    created_at      DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    started_at      DATETIME(3)  NULL,
    completed_at    DATETIME(3)  NULL,
    PRIMARY KEY (id),
    KEY idx_tasks_project (project_id, status),
    KEY idx_tasks_queue (status, priority, id),
    KEY idx_tasks_agent (agent_id, status),
    CONSTRAINT fk_tasks_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_tasks_parent FOREIGN KEY (parent_task_id) REFERENCES tasks (id) ON DELETE SET NULL,
    CONSTRAINT fk_tasks_agent FOREIGN KEY (agent_id) REFERENCES agents (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE task_dependencies (
    task_id            INT UNSIGNED NOT NULL,
    depends_on_task_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (task_id, depends_on_task_id),
    KEY idx_task_deps_reverse (depends_on_task_id),
    CONSTRAINT fk_task_deps_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE,
    CONSTRAINT fk_task_deps_dep FOREIGN KEY (depends_on_task_id) REFERENCES tasks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE task_attempts (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_id       INT UNSIGNED NOT NULL,
    attempt_no    INT UNSIGNED NOT NULL,
    agent_id      INT UNSIGNED NOT NULL,
    worker_name   VARCHAR(80)  NULL,
    status        ENUM('RUNNING','SUCCEEDED','FAILED','SKIPPED','ABANDONED','BLOCKED') NOT NULL DEFAULT 'RUNNING',
    ai_request_id BIGINT UNSIGNED NULL,
    error         VARCHAR(500) NULL,
    started_at    DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    finished_at   DATETIME(3)  NULL,
    PRIMARY KEY (id),
    KEY idx_attempts_task (task_id, attempt_no),
    CONSTRAINT fk_task_attempts_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE task_results (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_id           INT UNSIGNED NOT NULL,
    attempt_id        BIGINT UNSIGNED NULL,
    content           MEDIUMTEXT   NOT NULL,
    summary           VARCHAR(500) NOT NULL,
    completion_status VARCHAR(32)  NULL,
    input_tokens      INT UNSIGNED NULL,
    output_tokens     INT UNSIGNED NULL,
    ai_request_id     BIGINT UNSIGNED NULL,
    created_at        DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY idx_task_results_task (task_id, id),
    CONSTRAINT fk_task_results_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE task_logs (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_id    INT UNSIGNED NOT NULL,
    level      VARCHAR(10)  NOT NULL DEFAULT 'info',
    message    VARCHAR(500) NOT NULL,
    created_at DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY idx_task_logs_task (task_id, id),
    CONSTRAINT fk_task_logs_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Comunicazioni persistenti. visibility 'user' = conversazione con l'utente, 'internal' = tra agenti/sistema.
CREATE TABLE agent_messages (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id         INT UNSIGNED NULL,
    task_id            INT UNSIGNED NULL,
    parent_message_id  BIGINT UNSIGNED NULL,
    message_type       VARCHAR(24)  NOT NULL,
    visibility         ENUM('internal','user') NOT NULL DEFAULT 'internal',
    sender_type        ENUM('agent','user','system') NOT NULL,
    sender_agent_id    INT UNSIGNED NULL,
    sender_user_id     INT UNSIGNED NULL,
    recipient_type     ENUM('agent','user','all') NOT NULL,
    recipient_agent_id INT UNSIGNED NULL,
    priority           TINYINT UNSIGNED NOT NULL DEFAULT 4,
    content            MEDIUMTEXT   NOT NULL,
    read_at            DATETIME(3)  NULL,
    created_at         DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY idx_messages_project (project_id, id),
    KEY idx_messages_recipient (recipient_agent_id, read_at),
    KEY idx_messages_task (task_id),
    CONSTRAINT fk_messages_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_messages_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL,
    CONSTRAINT fk_messages_sender FOREIGN KEY (sender_agent_id) REFERENCES agents (id) ON DELETE SET NULL,
    CONSTRAINT fk_messages_recipient FOREIGN KEY (recipient_agent_id) REFERENCES agents (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registro eventi: la dashboard lo legge con un cursore (id crescente).
CREATE TABLE system_events (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_type VARCHAR(48)  NOT NULL,
    project_id INT UNSIGNED NULL,
    task_id    INT UNSIGNED NULL,
    agent_id   INT UNSIGNED NULL,
    message    VARCHAR(500) NOT NULL,
    data       TEXT         NULL,
    created_at DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY idx_events_project (project_id, id),
    KEY idx_events_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE worker_status (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name              VARCHAR(80)  NOT NULL,
    pid               INT UNSIGNED NULL,
    status            ENUM('RUNNING','IDLE','STOPPING','STOPPED','DEAD') NOT NULL DEFAULT 'IDLE',
    current_task_id   INT UNSIGNED NULL,
    stop_requested    TINYINT(1)   NOT NULL DEFAULT 0,
    tasks_done        INT UNSIGNED NOT NULL DEFAULT 0,
    last_error        VARCHAR(255) NULL,
    started_at        DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    last_heartbeat_at DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_worker_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE agents ADD CONSTRAINT fk_agents_current_task FOREIGN KEY (current_task_id) REFERENCES tasks (id) ON DELETE SET NULL;
ALTER TABLE ai_requests ADD CONSTRAINT fk_ai_requests_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL;
ALTER TABLE ai_requests ADD CONSTRAINT fk_ai_requests_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL;
ALTER TABLE ai_usage ADD CONSTRAINT fk_usage_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL;
ALTER TABLE ai_usage ADD CONSTRAINT fk_usage_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL;
ALTER TABLE agent_activity ADD CONSTRAINT fk_activity_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL;
ALTER TABLE agent_activity ADD CONSTRAINT fk_activity_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL;
