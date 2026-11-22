-- Fase 3: agenti (ruoli, configurazione, permessi, storico) e memoria a tre livelli.
-- Compatibile MySQL 8 / MariaDB. project_id / task_id restano senza FK fino alla Fase 4.

CREATE TABLE agent_roles (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug                VARCHAR(40)  NOT NULL,
    name                VARCHAR(80)  NOT NULL,
    description         VARCHAR(500) NULL,
    default_priority    TINYINT UNSIGNED NOT NULL DEFAULT 4,
    default_purpose     ENUM('general','code','reasoning','fast') NOT NULL DEFAULT 'general',
    default_prompt      MEDIUMTEXT   NOT NULL,
    default_competencies TEXT        NULL,
    default_permissions TEXT         NULL,
    default_temperature DECIMAL(3,2) NOT NULL DEFAULT 0.30,
    default_max_output  INT UNSIGNED NOT NULL DEFAULT 2048,
    is_builtin          TINYINT(1)   NOT NULL DEFAULT 0,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_agent_roles_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE agents (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_id          INT UNSIGNED NOT NULL,
    name             VARCHAR(80)  NOT NULL,
    slug             VARCHAR(90)  NOT NULL,
    description      VARCHAR(500) NULL,
    system_prompt    MEDIUMTEXT   NOT NULL,
    competencies     TEXT         NULL,
    status           ENUM('idle','working','waiting','blocked','error','offline') NOT NULL DEFAULT 'idle',
    status_since     DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    is_active        TINYINT(1)   NOT NULL DEFAULT 1,
    current_task_id  INT UNSIGNED NULL,
    tasks_completed  INT UNSIGNED NOT NULL DEFAULT 0,
    last_activity_at DATETIME(3)  NULL,
    created_by       INT UNSIGNED NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_agents_slug (slug),
    KEY idx_agents_status (status, is_active),
    CONSTRAINT fk_agents_role FOREIGN KEY (role_id) REFERENCES agent_roles (id),
    CONSTRAINT fk_agents_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE agent_configurations (
    agent_id           INT UNSIGNED NOT NULL,
    provider_id        INT UNSIGNED NOT NULL,
    model_row_id       INT UNSIGNED NULL,
    preferred_purpose  ENUM('general','code','reasoning','fast') NOT NULL DEFAULT 'general',
    temperature        DECIMAL(3,2) NOT NULL DEFAULT 0.30,
    max_output_tokens  INT UNSIGNED NOT NULL DEFAULT 2048,
    token_budget_task  INT UNSIGNED NULL,
    memory_top_k       TINYINT UNSIGNED NOT NULL DEFAULT 6,
    memory_char_budget INT UNSIGNED NOT NULL DEFAULT 2500,
    updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (agent_id),
    CONSTRAINT fk_agent_config_agent FOREIGN KEY (agent_id) REFERENCES agents (id) ON DELETE CASCADE,
    CONSTRAINT fk_agent_config_provider FOREIGN KEY (provider_id) REFERENCES api_providers (id),
    CONSTRAINT fk_agent_config_model FOREIGN KEY (model_row_id) REFERENCES provider_models (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Solo i permessi concessi: l'assenza di una riga significa "negato".
CREATE TABLE agent_permissions (
    agent_id   INT UNSIGNED NOT NULL,
    permission VARCHAR(60)  NOT NULL,
    PRIMARY KEY (agent_id, permission),
    CONSTRAINT fk_agent_permissions_agent FOREIGN KEY (agent_id) REFERENCES agents (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE agent_activity (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    agent_id       INT UNSIGNED NOT NULL,
    project_id     INT UNSIGNED NULL,
    task_id        INT UNSIGNED NULL,
    event_type     VARCHAR(32)  NOT NULL,
    message        VARCHAR(500) NOT NULL,
    ai_request_id  BIGINT UNSIGNED NULL,
    input_tokens   INT UNSIGNED NULL,
    output_tokens  INT UNSIGNED NULL,
    created_at     DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY idx_activity_agent (agent_id, created_at),
    KEY idx_activity_created (created_at),
    CONSTRAINT fk_activity_agent FOREIGN KEY (agent_id) REFERENCES agents (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Memoria: un'unica tabella con tre ambiti (agent / project / company).
-- scope_id: id agente o id progetto (polimorfico, senza FK), NULL per company.
CREATE TABLE memory_entries (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scope             ENUM('agent','project','company') NOT NULL,
    scope_id          INT UNSIGNED NULL,
    kind              VARCHAR(32)  NOT NULL,
    title             VARCHAR(190) NOT NULL,
    content           TEXT         NOT NULL,
    tags              VARCHAR(255) NULL,
    importance        TINYINT UNSIGNED NOT NULL DEFAULT 3,
    source_agent_id   INT UNSIGNED NULL,
    source_task_id    INT UNSIGNED NULL,
    created_by_user   INT UNSIGNED NULL,
    is_active         TINYINT(1)   NOT NULL DEFAULT 1,
    use_count         INT UNSIGNED NOT NULL DEFAULT 0,
    last_used_at      DATETIME     NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_memory_scope (scope, scope_id, is_active, importance),
    KEY idx_memory_kind (kind),
    CONSTRAINT fk_memory_user FOREIGN KEY (created_by_user) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE memory_relationships (
    id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    from_id  BIGINT UNSIGNED NOT NULL,
    to_id    BIGINT UNSIGNED NOT NULL,
    relation VARCHAR(32) NOT NULL DEFAULT 'related',
    PRIMARY KEY (id),
    UNIQUE KEY uq_memory_rel (from_id, to_id, relation),
    KEY idx_memory_rel_to (to_id),
    CONSTRAINT fk_memory_rel_from FOREIGN KEY (from_id) REFERENCES memory_entries (id) ON DELETE CASCADE,
    CONSTRAINT fk_memory_rel_to FOREIGN KEY (to_id) REFERENCES memory_entries (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE ai_requests ADD CONSTRAINT fk_ai_requests_agent FOREIGN KEY (agent_id) REFERENCES agents (id) ON DELETE SET NULL;
ALTER TABLE ai_usage ADD CONSTRAINT fk_usage_agent FOREIGN KEY (agent_id) REFERENCES agents (id) ON DELETE SET NULL;
