-- 0.9: proposte di modifica del Project Manager (da approvare) per progetti anche gia' conclusi.
CREATE TABLE project_proposals (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id   INT UNSIGNED NOT NULL,
    request_text TEXT         NOT NULL,
    summary      TEXT         NULL,
    plan_json    MEDIUMTEXT   NOT NULL,
    status       ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
    created_by   INT UNSIGNED NULL,
    decided_by   INT UNSIGNED NULL,
    created_at   DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    decided_at   DATETIME(3)  NULL,
    PRIMARY KEY (id),
    KEY idx_proposals_project (project_id, status),
    CONSTRAINT fk_proposals_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_proposals_created FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_proposals_decided FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
