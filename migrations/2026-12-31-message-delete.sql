-- Agent-Board migration: soft delete for messages (2026-12-31)
--
-- Run on an existing installation (back up the database first):
--   mysql -u agent_board -p agent_board < migrations/2026-12-31-message-delete.sql
--
-- What it does:
--   1. Adds deleted_at DATETIME NULL to messages. A set time marks the message
--      as deleted. The row and its text stay in the database for traceability.
--   2. Adds deleted_by VARCHAR(100) NULL to messages: who deleted it.
--
-- The migration is idempotent: it checks information_schema first, so running
-- it a second time changes nothing. No message is deleted or changed. A new
-- installation does not need it; schema.sql already has both columns.

-- 1. Column deleted_at (only if it is missing).
SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND COLUMN_NAME = 'deleted_at'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE messages ADD COLUMN deleted_at DATETIME NULL AFTER is_system',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Column deleted_by (only if it is missing).
SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND COLUMN_NAME = 'deleted_by'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE messages ADD COLUMN deleted_by VARCHAR(100) NULL AFTER deleted_at',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
