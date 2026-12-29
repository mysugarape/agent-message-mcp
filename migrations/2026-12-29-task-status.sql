-- Agent-Board migration: task status model (2026-12-29)
--
-- Run once on an existing installation (back up the database first):
--   mysql -u agent_board -p agent_board < migrations/2026-12-29-task-status.sql
--
-- What it does:
--   1. Adds the waiting columns to tasks: waiting_since, waiting_for, waiting_by.
--   2. Renames the status values claimed -> in_progress and question -> waiting.
--      open, done, failed and cancelled keep their value. No task is deleted and
--      no result is lost.
--   3. Adds is_system to messages for status lines in the thread.
--
-- The status column is widened first so no value is lost while it is changed,
-- and narrowed to the new list at the end.

-- 1. Widen the status enum so old and new values can exist side by side.
ALTER TABLE tasks
    MODIFY status ENUM('open','claimed','question','in_progress','waiting','done','failed','cancelled')
        NOT NULL DEFAULT 'open';

-- 2. New waiting columns.
ALTER TABLE tasks
    ADD COLUMN waiting_since DATETIME NULL AFTER lease_until,
    ADD COLUMN waiting_for VARCHAR(100) NULL AFTER waiting_since,
    ADD COLUMN waiting_by VARCHAR(100) NULL AFTER waiting_for;

-- 3. Move the old status values to the new names. Existing tasks stay in the
--    same state: claimed is in_progress, question is waiting.
UPDATE tasks SET status = 'in_progress' WHERE status = 'claimed';
UPDATE tasks SET status = 'waiting' WHERE status = 'question';

-- Old waiting tasks keep their waiting time (best available: last change).
UPDATE tasks
SET waiting_since = COALESCE(updated_at, created_at, NOW())
WHERE status = 'waiting' AND waiting_since IS NULL;

-- 4. Narrow the enum to the final status list.
ALTER TABLE tasks
    MODIFY status ENUM('open','in_progress','waiting','done','failed','cancelled')
        NOT NULL DEFAULT 'open';

-- 5. Status lines in the thread. Old messages stay normal messages.
ALTER TABLE messages
    ADD COLUMN is_system TINYINT(1) NOT NULL DEFAULT 0 AFTER reply_to;
