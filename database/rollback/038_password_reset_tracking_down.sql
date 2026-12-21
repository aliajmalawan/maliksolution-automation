-- Rollback of 038_password_reset_tracking: removes the two reset-tracking columns. Passwords, hashes and flags are not touched.
ALTER TABLE `users` DROP FOREIGN KEY `fk_users_pwreset_by`;
ALTER TABLE `users` DROP COLUMN `password_reset_by`, DROP COLUMN `password_reset_at`;
DELETE FROM migrations WHERE name='038_password_reset_tracking.php';
