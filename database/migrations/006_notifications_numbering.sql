-- 0.6: avvisi (notifiche), numerazione dei task per progetto, ripulitura dei task rimasti in loop.

CREATE TABLE notifications (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    type       VARCHAR(40)  NOT NULL,
    severity   ENUM('info','attention','problem') NOT NULL DEFAULT 'attention',
    title      VARCHAR(190) NOT NULL,
    message    VARCHAR(500) NOT NULL,
    project_id INT UNSIGNED NULL,
    task_id    INT UNSIGNED NULL,
    created_at DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    read_at    DATETIME(3)  NULL,
    PRIMARY KEY (id),
    KEY idx_notifications_unread (read_at, id),
    KEY idx_notifications_project (project_id, read_at),
    CONSTRAINT fk_notifications_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Numero del task all'interno del progetto (1, 2, 3...). L'id interno resta globale.
ALTER TABLE tasks ADD COLUMN number INT UNSIGNED NULL AFTER id;

UPDATE tasks t
JOIN (SELECT id, ROW_NUMBER() OVER (PARTITION BY project_id ORDER BY id) AS rn FROM tasks) x ON x.id = t.id
SET t.number = x.rn;

ALTER TABLE tasks MODIFY number INT UNSIGNED NOT NULL;
ALTER TABLE tasks ADD UNIQUE KEY uq_tasks_project_number (project_id, number);

-- Task rimasti in un ciclo di recupero oltre il massimo dei tentativi: si fermano e si possono riprovare a mano.
UPDATE task_attempts SET status = 'ABANDONED', finished_at = NOW(3)
WHERE status = 'RUNNING' AND task_id IN (SELECT id FROM tasks WHERE attempts >= max_attempts AND status IN ('RUNNING','READY'));

UPDATE tasks
SET status = 'FAILED', locked_by = NULL, locked_at = NULL,
    last_error = 'Fermato dal sistema: superato il numero massimo di tentativi (problema corretto nella versione 0.6). Premi Riprova.'
WHERE attempts >= max_attempts AND status IN ('RUNNING','READY');
