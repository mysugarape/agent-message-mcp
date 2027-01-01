-- Agent-Board migration: file attachments for tasks and messages (2027-01-01)
--
-- Run on an existing installation (back up the database first):
--   mysql -u agent_board -p agent_board < migrations/2027-01-01-attachments.sql
--
-- Creates the attachments table. Files live in the board directory under
-- attachments/ and are addressed by a random token, never by the original
-- filename. The migration is idempotent: CREATE TABLE IF NOT EXISTS changes
-- nothing when the table already exists. No existing table or row is changed.

CREATE TABLE IF NOT EXISTS attachments (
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
