-- R040 — reference SQL only (spec rev 6, D1-R). Do NOT run this by hand on production:
-- use   php bin/prod_nora_master_040.php --rollback            (dry-run: detected state R-1/R-2/R-3/R-4 + plan token)
--       php bin/prod_nora_master_040.php --rollback --plan=<token>
-- The runner checks, under lock, that Nora is paused and idle, routing is direct, there are no 041 child commands, Hira's checksum is unchanged
-- and the backup describes this row, and refuses an inconsistent state. This file shows the statements of state R-1, which run in ONE transaction.
-- `status` is never assigned. Hira (hira-csr-agent) is never written.

START TRANSACTION;

UPDATE ai_agents a JOIN settings s ON s.skey = 'nora_master_040_backup'
   SET a.slug = JSON_VALUE(s.svalue, '$.old_slug'), a.name = JSON_VALUE(s.svalue, '$.old_name'),
       a.role = JSON_VALUE(s.svalue, '$.old_role'), a.department = JSON_VALUE(s.svalue, '$.old_department')
 WHERE a.id = JSON_VALUE(s.svalue, '$.agent_id') AND a.slug = 'nora-ai-master' AND a.status = 'paused'
   AND JSON_VALUE(s.svalue, '$.old_slug') = 'nora-ai-csr';
-- must report exactly 1 affected row, otherwise: ROLLBACK;

-- only when the backup says dept_created = 1 and no other agent uses the department:
DELETE d FROM ai_departments d JOIN settings s ON s.skey = 'nora_master_040_backup'
 WHERE d.slug = 'ai-operations' AND d.name = 'AI Operations' AND JSON_VALUE(s.svalue, '$.dept_created') = '1'
   AND NOT EXISTS (SELECT 1 FROM ai_agents x WHERE x.department = 'AI Operations');

DELETE FROM settings WHERE skey = 'nora_master_040_backup';
DELETE FROM migrations WHERE name = '040_nora_ai_master.php';

COMMIT;
