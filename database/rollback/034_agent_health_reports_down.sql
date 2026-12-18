-- Rollback of 034_agent_health_reports: deletes the stored health reports. Agents show "Waiting for first report" again.
DROP TABLE IF EXISTS `ai_agent_health`;
DELETE FROM migrations WHERE name='034_agent_health_reports.php';
