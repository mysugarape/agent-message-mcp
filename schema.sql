-- Agent-Board: Tabellen für MySQL 8 (InnoDB, utf8mb4).
-- Einspielen: mysql -u <user> -p <datenbank> < schema.sql

CREATE TABLE projects (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(190) NOT NULL,
    description TEXT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_projects_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tasks (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id   INT UNSIGNED NOT NULL,
    request_key  VARCHAR(190) NOT NULL,
    title        VARCHAR(255) NOT NULL,
    body         MEDIUMTEXT NOT NULL,
    status       ENUM('open','claimed','question','done','failed','cancelled') NOT NULL DEFAULT 'open',
    result       MEDIUMTEXT NULL,
    claim_id     CHAR(36) NULL,
    lease_until  DATETIME NULL,
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tasks_request_key (request_key),
    KEY idx_tasks_status (status),
    KEY idx_tasks_project (project_id),
    KEY idx_tasks_lease (lease_until),
    CONSTRAINT fk_tasks_project FOREIGN KEY (project_id) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE messages (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_id    INT UNSIGNED NOT NULL,
    agent      VARCHAR(100) NOT NULL,
    text       MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_messages_task (task_id, id),
    CONSTRAINT fk_messages_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
