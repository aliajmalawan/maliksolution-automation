-- Rollback of 037_handover_phase1: removes the Inbox notification records and the priority / SLA / acknowledged columns.
-- Handovers, assignments and the AI pause state are not touched. Run BEFORE rolling back 033.
DROP TABLE IF EXISTS `handover_notifications`;
ALTER TABLE `handover_events` DROP INDEX `idx_handover_sla`, DROP COLUMN `acknowledged_at`, DROP COLUMN `sla_due_at`, DROP COLUMN `priority`;
DELETE FROM settings WHERE skey IN ('handover_preferred_user_id','handover_sla_urgent_minutes','handover_sla_normal_minutes');
DELETE FROM migrations WHERE name='037_handover_phase1.php';
