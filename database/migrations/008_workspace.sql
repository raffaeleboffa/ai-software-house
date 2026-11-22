-- Fase 5: workspace per progetto con file reali, versioni, registro delle operazioni.
-- Nessuna dipendenza esterna: versionamento e diff sono implementati dall'app.

CREATE TABLE workspace_files (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id         INT UNSIGNED NOT NULL,
    path               VARCHAR(255) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    current_version_id BIGINT UNSIGNED NULL,
    size_bytes         INT UNSIGNED NOT NULL DEFAULT 0,
    sha256             CHAR(64)     NOT NULL,
    is_deleted         TINYINT(1)   NOT NULL DEFAULT 0,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_ws_project_path (project_id, path),
    KEY idx_ws_project_deleted (project_id, is_deleted),
    CONSTRAINT fk_ws_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE file_versions (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    file_id     INT UNSIGNED NOT NULL,
    version_no  INT UNSIGNED NOT NULL,
    content     MEDIUMTEXT   NOT NULL,
    sha256      CHAR(64)     NOT NULL,
    size_bytes  INT UNSIGNED NOT NULL,
    operation   ENUM('CREATE','UPDATE','PATCH','DELETE','RESTORE','SYNC') NOT NULL,
    author_type ENUM('agent','user','system') NOT NULL,
    agent_id    INT UNSIGNED NULL,
    user_id     INT UNSIGNED NULL,
    task_id     INT UNSIGNED NULL,
    message     VARCHAR(255) NULL,
    created_at  DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_file_version (file_id, version_no),
    KEY idx_file_versions_task (task_id),
    CONSTRAINT fk_versions_file FOREIGN KEY (file_id) REFERENCES workspace_files (id) ON DELETE CASCADE,
    CONSTRAINT fk_versions_agent FOREIGN KEY (agent_id) REFERENCES agents (id) ON DELETE SET NULL,
    CONSTRAINT fk_versions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_versions_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE workspace_files ADD CONSTRAINT fk_ws_current_version FOREIGN KEY (current_version_id) REFERENCES file_versions (id) ON DELETE SET NULL;

-- Registro di tutte le operazioni tentate sui file, anche quelle rifiutate (con il motivo).
CREATE TABLE file_operations (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id INT UNSIGNED NOT NULL,
    task_id    INT UNSIGNED NULL,
    agent_id   INT UNSIGNED NULL,
    user_id    INT UNSIGNED NULL,
    operation  VARCHAR(16)  NOT NULL,
    path       VARCHAR(255) NOT NULL,
    status     ENUM('APPLIED','REJECTED') NOT NULL,
    detail     VARCHAR(500) NULL,
    created_at DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY idx_file_ops_project (project_id, id),
    CONSTRAINT fk_file_ops_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_file_ops_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL,
    CONSTRAINT fk_file_ops_agent FOREIGN KEY (agent_id) REFERENCES agents (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Analista, architetto e designer salvano i loro documenti nel workspace.
INSERT IGNORE INTO agent_permissions (agent_id, permission)
SELECT a.id, 'workspace.write' FROM agents a JOIN agent_roles r ON r.id = a.role_id
WHERE r.slug IN ('business_analyst', 'software_architect', 'ui_ux_designer');

UPDATE agent_roles SET default_permissions = REPLACE(default_permissions, '"workspace.read"', '"workspace.read","workspace.write"')
WHERE slug IN ('business_analyst', 'software_architect', 'ui_ux_designer') AND default_permissions NOT LIKE '%workspace.write%';
