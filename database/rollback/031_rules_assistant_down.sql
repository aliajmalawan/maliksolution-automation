-- Rollback of 031_rules_assistant: removes the match log and the added rule columns. Old rules (keyword, reply, channel, active) are kept.
-- Rules that use match_type 'word' are converted to 'contains' first so the old column definition fits.
DROP TABLE IF EXISTS `rules_log`;
UPDATE automation_rules SET match_type='contains' WHERE match_type='word';
ALTER TABLE `automation_rules` MODIFY `match_type` enum('contains','exact','starts_with') NOT NULL DEFAULT 'contains';
ALTER TABLE `automation_rules` DROP COLUMN `name`, DROP COLUMN `rule_type`, DROP COLUMN `phrases`, DROP COLUMN `priority`, DROP COLUMN `hours_scope`, DROP COLUMN `cooldown_minutes`, DROP COLUMN `updated_by`, DROP COLUMN `updated_at`;
DELETE FROM migrations WHERE name='031_rules_assistant.php';
