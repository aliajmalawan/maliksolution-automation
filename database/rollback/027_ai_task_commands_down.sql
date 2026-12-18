-- Rollback of 027_ai_task_commands: removes the Command Center submissions. Tasks already recorded in ai_agent_tasks are kept.
DROP TABLE IF EXISTS `ai_task_requests`;
DELETE FROM migrations WHERE name='027_ai_task_commands.php';
