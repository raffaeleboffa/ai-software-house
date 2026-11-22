-- Fase 1: utenti, impostazioni, throttling login, log di sistema.
-- Tutti i DATETIME sono in UTC (la connessione imposta time_zone = '+00:00').

CREATE TABLE users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username      VARCHAR(64)  NOT NULL,
    email         VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('admin','operator','viewer') NOT NULL DEFAULT 'viewer',
    is_active     TINYINT(1)   NOT NULL DEFAULT 1,
    last_login_at DATETIME     NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_settings (
    user_id       INT UNSIGNED NOT NULL,
    setting_key   VARCHAR(100) NOT NULL,
    setting_value JSON         NOT NULL,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, setting_key),
    CONSTRAINT fk_user_settings_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip           VARCHAR(45)  NOT NULL,
    login        VARCHAR(190) NOT NULL,
    succeeded    TINYINT(1)   NOT NULL DEFAULT 0,
    attempted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_pair (ip, login, attempted_at),
    KEY idx_login_attempts_ip (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_settings (
    setting_key   VARCHAR(100) NOT NULL,
    setting_value JSON         NOT NULL,
    is_secret     TINYINT(1)   NOT NULL DEFAULT 0,
    updated_by    INT UNSIGNED NULL,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key),
    CONSTRAINT fk_system_settings_user FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- project_id / task_id / agent_id sono senza FOREIGN KEY: le tabelle di destinazione
-- nascono nelle fasi successive e i log devono sopravvivere alla loro cancellazione.
CREATE TABLE system_logs (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ref             CHAR(16)     NOT NULL,
    level           ENUM('debug','info','warning','error','critical') NOT NULL,
    category        VARCHAR(32)  NOT NULL DEFAULT 'GENERAL',
    component       VARCHAR(64)  NOT NULL DEFAULT 'app',
    message         TEXT         NOT NULL,
    context         JSON         NULL,
    exception_class VARCHAR(190) NULL,
    stack_trace     MEDIUMTEXT   NULL,
    project_id      INT UNSIGNED NULL,
    task_id         INT UNSIGNED NULL,
    agent_id        INT UNSIGNED NULL,
    created_at      DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY idx_system_logs_ref (ref),
    KEY idx_system_logs_created (created_at),
    KEY idx_system_logs_level (level, created_at),
    KEY idx_system_logs_category (category, created_at),
    KEY idx_system_logs_task (task_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
