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
    status       ENUM('open','in_progress','waiting','done','failed','cancelled') NOT NULL DEFAULT 'open',
    result       MEDIUMTEXT NULL,
    claim_id     CHAR(36) NULL,
    -- Token name ('name' in config.php) that owns the current claim. NULL for
    -- legacy claims created before claim ownership tracking.
    claim_token  VARCHAR(100) NULL,
    lease_until  DATETIME NULL,
    waiting_since DATETIME NULL,
    waiting_for  VARCHAR(100) NULL,
    waiting_by   VARCHAR(100) NULL,
    archived_at  DATETIME NULL,
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tasks_request_key (request_key),
    KEY idx_tasks_status (status),
    KEY idx_tasks_project (project_id),
    KEY idx_tasks_lease (lease_until),
    KEY idx_tasks_archived (archived_at),
    CONSTRAINT fk_tasks_project FOREIGN KEY (project_id) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nachrichten eines Threads (eine Aufgabe = ein Thread).
-- is_question: 1 = Rückfrage. reply_to: ID der Nachricht, auf die geantwortet
-- wird (gleiche Aufgabe, per Werkzeug geprüft; kein Fremdschlüssel, damit
-- Löschen einer Aufgabe sauber kaskadiert).
-- is_system: 1 = Statuszeile (übernommen, wartet auf Antwort, Antwort erhalten,
-- erledigt, abgebrochen); agent ist dann der Auslöser.
-- deleted_at / deleted_by: soft delete. Deleted messages stay in the database
-- for traceability, but all normal queries hide them.
CREATE TABLE messages (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_id     INT UNSIGNED NOT NULL,
    agent       VARCHAR(100) NOT NULL,
    text        MEDIUMTEXT NOT NULL,
    is_question TINYINT(1) NOT NULL DEFAULT 0,
    reply_to    BIGINT UNSIGNED NULL,
    is_system   TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at  DATETIME NULL,
    deleted_by  VARCHAR(100) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_messages_task (task_id, id),
    KEY idx_messages_reply_to (reply_to),
    CONSTRAINT fk_messages_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lesestand pro Token und Aufgabe: höchste gelesene Nachrichten-ID.
-- token_name ist der Absender-Name des Tokens ('name' in config.php).
CREATE TABLE task_reads (
    token_name      VARCHAR(100) NOT NULL,
    task_id         INT UNSIGNED NOT NULL,
    last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (token_name, task_id),
    KEY idx_task_reads_task (task_id),
    CONSTRAINT fk_task_reads_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Anzeigenamen pro Token, auf der Ansichtsseite änderbar.
-- token_name ist der 'name' des Tokens in config.php. Fehlt ein Eintrag oder
-- ist er leer, gilt der Token-Name.
CREATE TABLE agent_names (
    token_name   VARCHAR(100) NOT NULL,
    display_name VARCHAR(100) NOT NULL,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (token_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- File attachments for tasks (message_id NULL) or single messages.
-- Files live in attachments/ under a random token filename; the original
-- filename is only shown to users. Deleting an attachment removes the row
-- and the file.
CREATE TABLE attachments (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_id     INT UNSIGNED NOT NULL,
    message_id  BIGINT UNSIGNED NULL,
    filename    VARCHAR(255) NOT NULL,
    token       CHAR(64) NOT NULL,
    mime_type   VARCHAR(100) NOT NULL,
    size_bytes  BIGINT UNSIGNED NOT NULL,
    uploaded_by VARCHAR(100) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_attachments_token (token),
    KEY idx_attachments_task (task_id, id),
    KEY idx_attachments_message (message_id),
    CONSTRAINT fk_attachments_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE,
    CONSTRAINT fk_attachments_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
