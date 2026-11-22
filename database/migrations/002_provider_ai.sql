-- Fase 2: provider AI, credenziali cifrate, modelli, coda richieste, rate limiter, uso token.
-- Compatibile con MySQL 8 e MariaDB (XAMPP). DATETIME(3) in UTC.

CREATE TABLE api_providers (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug                VARCHAR(40)  NOT NULL,
    name                VARCHAR(100) NOT NULL,
    driver              VARCHAR(40)  NOT NULL DEFAULT 'openai_compatible',
    base_url            VARCHAR(255) NOT NULL,
    is_enabled          TINYINT(1)   NOT NULL DEFAULT 1,
    rpm_limit           INT UNSIGNED NOT NULL DEFAULT 30,
    safety_buffer       INT UNSIGNED NOT NULL DEFAULT 3,
    window_seconds      INT UNSIGNED NOT NULL DEFAULT 60,
    max_concurrency     INT UNSIGNED NOT NULL DEFAULT 2,
    retry_max           INT UNSIGNED NOT NULL DEFAULT 4,
    retry_base_delay_s  INT UNSIGNED NOT NULL DEFAULT 5,
    retry_max_delay_s   INT UNSIGNED NOT NULL DEFAULT 60,
    request_timeout_s   INT UNSIGNED NOT NULL DEFAULT 120,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_api_providers_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO api_providers (slug, name, driver, base_url)
VALUES ('nvidia', 'NVIDIA NIM', 'openai_compatible', 'https://integrate.api.nvidia.com/v1');

CREATE TABLE provider_credentials (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_id       INT UNSIGNED NOT NULL,
    label             VARCHAR(100) NOT NULL,
    api_key_encrypted TEXT         NOT NULL,
    key_hint          VARCHAR(12)  NOT NULL,
    is_active         TINYINT(1)   NOT NULL DEFAULT 1,
    rpm_limit         INT UNSIGNED NULL,
    blocked_until     DATETIME(3)  NULL,
    block_reason      VARCHAR(190) NULL,
    last_used_at      DATETIME(3)  NULL,
    last_error        VARCHAR(255) NULL,
    created_by        INT UNSIGNED NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_credentials_provider (provider_id, is_active),
    CONSTRAINT fk_credentials_provider FOREIGN KEY (provider_id) REFERENCES api_providers (id) ON DELETE CASCADE,
    CONSTRAINT fk_credentials_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE provider_models (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_id       INT UNSIGNED NOT NULL,
    model_id          VARCHAR(190) NOT NULL,
    display_name      VARCHAR(190) NULL,
    purpose           ENUM('general','code','reasoning','fast') NOT NULL DEFAULT 'general',
    context_window    INT UNSIGNED NULL,
    max_output_tokens INT UNSIGNED NULL,
    rpm_limit         INT UNSIGNED NULL,
    is_enabled        TINYINT(1)   NOT NULL DEFAULT 0,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_models_provider_model (provider_id, model_id),
    CONSTRAINT fk_models_provider FOREIGN KEY (provider_id) REFERENCES api_providers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- agent_id / project_id / task_id senza FK: le tabelle nascono nelle fasi 3-4.
CREATE TABLE ai_requests (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    parent_request_id       BIGINT UNSIGNED NULL,
    agent_id                INT UNSIGNED NULL,
    project_id              INT UNSIGNED NULL,
    task_id                 INT UNSIGNED NULL,
    purpose                 VARCHAR(60)  NULL,
    provider_id             INT UNSIGNED NOT NULL,
    model_row_id            INT UNSIGNED NULL,
    credential_id           INT UNSIGNED NULL,
    priority                TINYINT UNSIGNED NOT NULL DEFAULT 4,
    status                  ENUM('QUEUED','RUNNING','COMPLETED','FAILED','CANCELLED') NOT NULL DEFAULT 'QUEUED',
    completion_status       VARCHAR(32)  NULL,
    messages                MEDIUMTEXT   NOT NULL,
    temperature             DECIMAL(3,2) NULL,
    max_output_tokens       INT UNSIGNED NOT NULL DEFAULT 1024,
    estimated_input_tokens  INT UNSIGNED NOT NULL DEFAULT 0,
    input_tokens            INT UNSIGNED NULL,
    output_tokens           INT UNSIGNED NULL,
    attempts                INT UNSIGNED NOT NULL DEFAULT 0,
    response_text           MEDIUMTEXT   NULL,
    finish_reason           VARCHAR(40)  NULL,
    error_category          VARCHAR(32)  NULL,
    error_code              VARCHAR(40)  NULL,
    error_message           VARCHAR(500) NULL,
    not_before              DATETIME(3)  NULL,
    locked_by               VARCHAR(80)  NULL,
    locked_at               DATETIME(3)  NULL,
    queued_at               DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    started_at              DATETIME(3)  NULL,
    finished_at             DATETIME(3)  NULL,
    wait_ms                 BIGINT UNSIGNED NOT NULL DEFAULT 0,
    exec_ms                 INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_ai_requests_queue (status, priority, queued_at),
    KEY idx_ai_requests_ready (status, not_before),
    KEY idx_ai_requests_task (task_id),
    KEY idx_ai_requests_finished (finished_at),
    CONSTRAINT fk_ai_requests_provider FOREIGN KEY (provider_id) REFERENCES api_providers (id),
    CONSTRAINT fk_ai_requests_model FOREIGN KEY (model_row_id) REFERENCES provider_models (id) ON DELETE SET NULL,
    CONSTRAINT fk_ai_requests_credential FOREIGN KEY (credential_id) REFERENCES provider_credentials (id) ON DELETE SET NULL,
    CONSTRAINT fk_ai_requests_parent FOREIGN KEY (parent_request_id) REFERENCES ai_requests (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ai_request_attempts (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id     BIGINT UNSIGNED NOT NULL,
    attempt_no     INT UNSIGNED NOT NULL,
    credential_id  INT UNSIGNED NULL,
    started_at     DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    finished_at    DATETIME(3)  NULL,
    http_status    SMALLINT UNSIGNED NULL,
    error_category VARCHAR(32)  NULL,
    error_code     VARCHAR(40)  NULL,
    error_message  VARCHAR(500) NULL,
    retry_after_s  INT UNSIGNED NULL,
    duration_ms    INT UNSIGNED NULL,
    input_tokens   INT UNSIGNED NULL,
    output_tokens  INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_attempts_request (request_id, attempt_no),
    KEY idx_attempts_status (http_status, started_at),
    CONSTRAINT fk_attempts_request FOREIGN KEY (request_id) REFERENCES ai_requests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ai_usage (
    id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id             BIGINT UNSIGNED NOT NULL,
    provider_id            INT UNSIGNED NOT NULL,
    model_row_id           INT UNSIGNED NULL,
    agent_id               INT UNSIGNED NULL,
    project_id             INT UNSIGNED NULL,
    task_id                INT UNSIGNED NULL,
    estimated_input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    input_tokens           INT UNSIGNED NOT NULL DEFAULT 0,
    output_tokens          INT UNSIGNED NOT NULL DEFAULT 0,
    created_at             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_usage_request (request_id),
    KEY idx_usage_created (created_at),
    KEY idx_usage_agent (agent_id, created_at),
    KEY idx_usage_project (project_id, created_at),
    CONSTRAINT fk_usage_request FOREIGN KEY (request_id) REFERENCES ai_requests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ogni riga = uno slot concesso dal rate limiter. Conteggio RPM = righe nella finestra;
-- richieste in corso = righe con released_at NULL e lease non scaduto.
CREATE TABLE rate_limit_slots (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_id   INT UNSIGNED NOT NULL,
    credential_id INT UNSIGNED NOT NULL,
    model_row_id  INT UNSIGNED NULL,
    request_id    BIGINT UNSIGNED NULL,
    granted_at    DATETIME(3) NOT NULL,
    lease_until   DATETIME(3) NOT NULL,
    released_at   DATETIME(3) NULL,
    PRIMARY KEY (id),
    KEY idx_slots_credential_window (credential_id, granted_at),
    KEY idx_slots_credential_open (credential_id, released_at),
    KEY idx_slots_model_window (model_row_id, granted_at),
    KEY idx_slots_provider_window (provider_id, granted_at),
    CONSTRAINT fk_slots_credential FOREIGN KEY (credential_id) REFERENCES provider_credentials (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limit_events (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_id   INT UNSIGNED NOT NULL,
    credential_id INT UNSIGNED NULL,
    request_id    BIGINT UNSIGNED NULL,
    event_type    VARCHAR(32)  NOT NULL,
    wait_ms       INT UNSIGNED NOT NULL DEFAULT 0,
    detail        VARCHAR(255) NULL,
    created_at    DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY idx_rl_events_provider (provider_id, created_at),
    KEY idx_rl_events_type (event_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
