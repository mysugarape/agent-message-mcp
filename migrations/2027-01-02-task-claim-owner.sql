-- Agent-Board migration: claim owner tracking (2027-01-02)
--
-- Run on an existing installation (back up the database first):
--   mysql -u agent_board -p agent_board < migrations/2027-01-02-task-claim-owner.sql
--
-- What it does:
--   1. Adds claim_token VARCHAR(100) NULL to tasks. It stores the token name
--      ('name' in config.php) that owns the current claim_id.
--   2. Backfills claim_token for waiting tasks where waiting_by already names
--      the token that owns the claim. In-progress legacy claims stay NULL.
--
-- The migration is idempotent: it checks information_schema first, so running
-- it a second time changes nothing (the backfill only touches rows where
-- claim_token IS NULL). A new installation does not need it; schema.sql
-- already has the column.
--
-- Limits:
--   - Claims created before this migration have claim_token NULL. They keep
--     working with the existing claim_id, but recover_claim cannot verify their
--     owner and therefore cannot return their claim_id. The holder still has
--     its claim_id; otherwise the lease expires and the task goes back to open.
--   - Run this migration before deploying the new tools.php: claim_task writes
--     claim_token.

-- 1. Column claim_token (only if it is missing).
SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND COLUMN_NAME = 'claim_token'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE tasks ADD COLUMN claim_token VARCHAR(100) NULL AFTER claim_id',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Backfill waiting tasks from waiting_by (only rows without an owner yet).
UPDATE tasks
SET claim_token = waiting_by
WHERE claim_id IS NOT NULL
  AND claim_token IS NULL
  AND waiting_by IS NOT NULL
  AND waiting_by <> '';
