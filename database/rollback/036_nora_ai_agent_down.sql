-- Rollback of 036_nora_ai_agent.php. Removes ONLY the Nora AI row, and only while it has no tasks (history is never deleted).
-- If it has tasks, pause it instead:  UPDATE ai_agents SET status='paused' WHERE slug='nora-ai-csr'
DELETE FROM ai_agents WHERE slug='nora-ai-csr'
  AND NOT EXISTS (SELECT 1 FROM ai_agent_tasks t WHERE t.agent_id = ai_agents.id)
  AND NOT EXISTS (SELECT 1 FROM ai_task_requests r WHERE r.agent_id = ai_agents.id);
DELETE FROM migrations WHERE name='036_nora_ai_agent.php';
