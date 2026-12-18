-- Rollback of 035_rules_ai_mode: numbers in "rules_ai" fall back to "rules" (the CSR Agent stops answering unmatched messages on them).
UPDATE whatsapp_channels SET automation_mode='rules' WHERE automation_mode='rules_ai';
ALTER TABLE whatsapp_channels MODIFY COLUMN automation_mode ENUM('off','ai','rules') NOT NULL DEFAULT 'rules';
DELETE FROM migrations WHERE name='035_rules_ai_mode.php';
