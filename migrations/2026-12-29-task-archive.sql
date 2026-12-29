-- Agent-Board migration: daily archive for done tasks (2026-12-29)
--
-- Run on an existing installation (back up the database first):
--   mysql -u agent_board -p agent_board < migrations/2026-12-29-task-archive.sql
--
-- What it does:
--   1. Adds archived_at DATETIME NULL to tasks. Status stays 'done'; no task,
--      message or result is deleted.
--   2. Adds the index idx_tasks_archived on archived_at.
--
-- The migration is idempotent: it checks information_schema first, so running
-- it a second time changes nothing. A new installation does not need it;
-- schema.sql already has the column and the index.

-- 1. Column archived_at (only if it is missing).
SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND COLUMN_NAME = 'archived_at'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE tasks ADD COLUMN archived_at DATETIME NULL AFTER waiting_by',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Index on archived_at (only if it is missing).
SET @idx_exists := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND INDEX_NAME = 'idx_tasks_archived'
);
SET @sql := IF(@idx_exists = 0,
    'ALTER TABLE tasks ADD KEY idx_tasks_archived (archived_at)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Existing done tasks are archived by the normal daily run on the first
--    board request (only done tasks finished before today, Europe/Berlin).
