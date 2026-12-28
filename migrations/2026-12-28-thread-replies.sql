-- Agent-Board migration: thread replies (2026-12-28)
--
-- Run once on an existing installation:
--   mysql -u agent_board -p agent_board < migrations/2026-12-28-thread-replies.sql
-- Back up the database first (for example with mysqldump).
--
-- Section A adds the new columns to messages (is_question, reply_to).
-- Section B moves the answer task "Antwort von Buddy – Team steht" into the
-- thread "Hallo Buddy" as a message from Buddy, sets the thread back to done
-- and deletes the duplicate answer task. If you have no such answer task,
-- Section B does nothing. To run only Section A, use the statement below and
-- skip Section B. The data move only runs when it is not done yet.

-- ---------------------------------------------------------------------------
-- Section A: schema change
-- ---------------------------------------------------------------------------

ALTER TABLE messages
    ADD COLUMN is_question TINYINT(1) NOT NULL DEFAULT 0 AFTER text,
    ADD COLUMN reply_to BIGINT UNSIGNED NULL AFTER is_question,
    ADD KEY idx_messages_reply_to (reply_to);

-- ---------------------------------------------------------------------------
-- Section B: move the answer task into the thread (one-time data migration)
-- ---------------------------------------------------------------------------

START TRANSACTION;

-- Thread "Hallo Buddy" and the answer task "Antwort von Buddy – Team steht".
SET @thread_id = (
    SELECT id FROM tasks WHERE title = 'Hallo Buddy' ORDER BY id ASC LIMIT 1
);
SET @answer_task_id = (
    SELECT id FROM tasks
    WHERE title = 'Antwort von Buddy – Team steht'
      AND (@thread_id IS NULL OR id <> @thread_id)
    ORDER BY id ASC LIMIT 1
);

-- The question to reference: the newest question message in the thread, else
-- the newest message that is not from Buddy, else the newest message. NULL
-- when the thread has no messages yet.
SET @question_id = COALESCE(
    (SELECT id FROM messages
     WHERE task_id = @thread_id AND is_question = 1
     ORDER BY id DESC LIMIT 1),
    (SELECT id FROM messages
     WHERE task_id = @thread_id AND agent <> 'Buddy'
     ORDER BY id DESC LIMIT 1),
    (SELECT id FROM messages
     WHERE task_id = @thread_id
     ORDER BY id DESC LIMIT 1)
);

-- Text of the answer: newest message of the answer task, otherwise its body.
SET @answer_text = (
    SELECT COALESCE(
        NULLIF(TRIM((
            SELECT m.text FROM messages m
            WHERE m.task_id = @answer_task_id
            ORDER BY m.id DESC LIMIT 1
        )), ''),
        (SELECT t.body FROM tasks t WHERE t.id = @answer_task_id)
    )
);
SET @answer_time = (SELECT created_at FROM tasks WHERE id = @answer_task_id);
SET @answer_result = (
    SELECT NULLIF(TRIM(result), '') FROM tasks WHERE id = @answer_task_id
);

-- 1. The answer becomes a message from Buddy in the thread, with reply_to on
--    the question. The original time of the answer task is kept.
INSERT INTO messages (task_id, agent, text, is_question, reply_to, created_at)
SELECT @thread_id, 'Buddy', @answer_text, 0, @question_id, COALESCE(@answer_time, NOW())
FROM DUAL
WHERE @thread_id IS NOT NULL
  AND @answer_task_id IS NOT NULL
  AND @answer_text IS NOT NULL
  AND TRIM(@answer_text) <> ''
  AND NOT EXISTS (
      SELECT 1 FROM messages m
      WHERE m.task_id = @thread_id
        AND m.reply_to = @question_id
        AND m.reply_to IS NOT NULL
        AND m.agent = 'Buddy'
        AND m.text = @answer_text
  );

-- 2. The thread is done again. The answer is the result (fall back to the old
--    result of the answer task, then to the answer text).
UPDATE tasks
SET status = 'done',
    result = COALESCE(@answer_result, @answer_text),
    claim_id = NULL,
    lease_until = NULL
WHERE id = @thread_id
  AND @answer_task_id IS NOT NULL;

-- 3. Remove the duplicate answer task. Its own messages are deleted with it
--    (ON DELETE CASCADE); the answer now lives in the thread.
DELETE FROM tasks
WHERE id = @answer_task_id
  AND @thread_id IS NOT NULL
  AND @answer_task_id <> @thread_id;

COMMIT;
