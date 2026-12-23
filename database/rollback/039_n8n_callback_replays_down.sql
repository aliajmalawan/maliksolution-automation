-- Rollback of 039_n8n_callback_replays: drops the replay store only (it holds hashes of signatures, nothing else).
-- Safe at any time: set N8N_AI_TASKS_CALLBACK_HMAC=off (or optional with no signed callbacks) first, otherwise signed callbacks answer 503 until re-created.
DROP TABLE IF EXISTS `n8n_callback_replays`;
DELETE FROM migrations WHERE name='039_n8n_callback_replays.php';
