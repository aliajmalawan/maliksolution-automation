-- Rollback of 033_handover_events: deletes the handover history (conversations, messages, assignments and the AI pause state are not touched).
DROP TABLE IF EXISTS `handover_events`;
DELETE FROM migrations WHERE name='033_handover_events.php';
