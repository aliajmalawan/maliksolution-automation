<?php
/**
 * 038 — Admin password reset tracking (Agents & Teams → Passwords).
 *
 *   users.password_reset_at  DATETIME NULL  when an administrator last reset this account's password (application clock)
 *   users.password_reset_by  INT NULL       which administrator did it (FK users.id, ON DELETE SET NULL)
 *
 * Additive and idempotent. NO password, hash or plaintext is stored here; existing rows are untouched (both columns stay NULL), so every
 * current password, must_change_password flag and session keeps working exactly as before.
 * AuthMiddleware ends a session that was created before password_reset_at (so an old session cannot outlive an admin reset).
 * Rollback: database/rollback/038_password_reset_tracking_down.sql
 */
return static function (PDO $pdo): void {
    $has = fn(string $c): bool => (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE '$c'")->fetch();
    if (!$has('password_reset_at')) $pdo->exec("ALTER TABLE `users` ADD COLUMN `password_reset_at` datetime DEFAULT NULL AFTER `password_changed_at`");
    if (!$has('password_reset_by')) $pdo->exec("ALTER TABLE `users` ADD COLUMN `password_reset_by` int(11) DEFAULT NULL AFTER `password_reset_at`");
    $fk = $pdo->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='users' AND CONSTRAINT_NAME='fk_users_pwreset_by'")->fetch();
    if (!$fk) $pdo->exec("ALTER TABLE `users` ADD CONSTRAINT `fk_users_pwreset_by` FOREIGN KEY (`password_reset_by`) REFERENCES `users` (`id`) ON DELETE SET NULL");
};
